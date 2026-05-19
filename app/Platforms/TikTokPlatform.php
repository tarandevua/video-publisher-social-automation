<?php

declare(strict_types=1);

namespace App\Platforms;

use App\Config\Config;
use App\Services\Logger;
use App\Services\TokenManager;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

/**
 * TikTok video publisher using the TikTok Content Posting API.
 *
 * ============================================================
 * IMPORTANT — TikTok API Limitations (as of 2024)
 * ============================================================
 * 1. The Content Posting API requires applying for access at
 *    https://developers.tiktok.com/ and going through app review.
 *
 * 2. Personal accounts cannot use direct post (DIRECT_POST).
 *    Only approved Business/Creator accounts get that permission.
 *
 * 3. Without DIRECT_POST approval, use "INBOX" mode — the video
 *    lands in the user's TikTok "Drafts/Inbox" and they publish it
 *    manually. This is the only reliable non-scraping option.
 *
 * 4. TikTok refreshes tokens every 24h; refresh tokens last 365 days.
 *
 * Flow (DIRECT_POST):
 *   1. POST /v2/post/publish/video/init/ — get upload URL + publish_id
 *   2. PUT upload URL — upload the video binary
 *   3. GET /v2/post/publish/status/fetch/ — poll until PUBLISH_COMPLETE
 *
 * Flow (INBOX / unreviewed):
 *   1. POST /v2/post/publish/inbox/video/init/ — get upload URL
 *   2. PUT upload URL — upload the video
 *
 * Docs: https://developers.tiktok.com/doc/content-posting-api-get-started
 * ============================================================
 */
final class TikTokPlatform extends AbstractPlatform
{
    private const API_BASE = 'https://open.tiktokapis.com/v2';

    private TokenManager $tokenManager;
    private string $tokenPath;
    private string $privacyLevel;

    /** @var array<string, mixed> */
    private array $token = [];

    public function __construct()
    {
        parent::__construct();

        $this->tokenManager = new TokenManager();
        $this->tokenPath    = Config::getString('TIKTOK_TOKEN_PATH', 'storage/tiktok_token.json');
        $this->privacyLevel = Config::getString('TIKTOK_PRIVACY_LEVEL', 'PUBLIC_TO_EVERYONE');
    }

    public function getName(): string
    {
        return 'tiktok';
    }

    public function validateCredentials(): bool
    {
        try {
            $this->loadAndRefreshToken();

            $response = $this->http->get(self::API_BASE . '/user/info/', [
                'query'   => ['fields' => 'open_id,union_id,display_name'],
                'headers' => $this->authHeaders(),
            ]);

            $data = json_decode($response->getBody()->getContents(), true);

            if (($data['error']['code'] ?? '') !== 'ok') {
                $this->logError('Credential validation failed', ['response' => $data]);

                return false;
            }

            $displayName = $data['data']['user']['display_name'] ?? 'unknown';
            $this->log('Credentials valid', ['display_name' => $displayName]);

            return true;
        } catch (RuntimeException $e) {
            $this->logError('Credential validation failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * @param array<string, mixed> $content
     */
    public function publish(array $content): string
    {
        if (Config::isDryRun()) {
            $this->log('DRY RUN — skipping actual upload', ['content_id' => $content['id']]);

            return 'dry_run_tiktok_' . $content['id'];
        }

        $this->loadAndRefreshToken();

        // Check if account has DIRECT_POST permission
        $hasDirectPost = $this->checkDirectPostPermission();

        if ($hasDirectPost) {
            return $this->publishDirect($content);
        }

        $this->log('DIRECT_POST not available — using INBOX mode (video will go to drafts)');

        return $this->publishToInbox($content);
    }

    /**
     * Direct post flow (requires API approval).
     *
     * @param  array<string, mixed> $content
     */
    private function publishDirect(array $content): string
    {
        $description = $this->buildCaption($content);
        $videoUrl    = $content['video_url'];

        $this->log('Initiating direct post', ['content_id' => $content['id']]);

        // Step 1: Init upload
        [$publishId, $uploadUrl, $chunkSize] = $this->retry->execute(
            fn () => $this->initDirectPost($description),
            'tiktok_init_direct_post'
        );

        // Step 2: Upload the video
        $this->retry->execute(
            fn () => $this->uploadVideoChunked($uploadUrl, $videoUrl, $chunkSize),
            'tiktok_upload_video'
        );

        // Step 3: Poll publish status
        $postId = $this->retry->execute(
            fn () => $this->pollPublishStatus($publishId),
            'tiktok_poll_publish'
        );

        $this->log('Direct post successful', ['post_id' => $postId]);

        return $postId;
    }

    /**
     * Inbox post flow (no special approval needed).
     *
     * @param  array<string, mixed> $content
     */
    private function publishToInbox(array $content): string
    {
        $videoUrl = $content['video_url'];

        $this->log('Initiating inbox post (draft)', ['content_id' => $content['id']]);

        // Init
        [$publishId, $uploadUrl, $chunkSize] = $this->retry->execute(
            fn () => $this->initInboxPost(),
            'tiktok_init_inbox_post'
        );

        // Upload
        $this->retry->execute(
            fn () => $this->uploadVideoChunked($uploadUrl, $videoUrl, $chunkSize),
            'tiktok_upload_inbox_video'
        );

        $this->log('Inbox post submitted (check TikTok app drafts)', ['publish_id' => $publishId]);

        return $publishId;
    }

    /**
     * Initialize a direct post and return [publishId, uploadUrl, chunkSize].
     *
     * @return array{string, string, int}
     */
    private function initDirectPost(string $description): array
    {
        $payload = [
            'post_info' => [
                'title'                => mb_substr($description, 0, 150),
                'privacy_level'        => $this->privacyLevel,
                'disable_comment'      => Config::getBool('TIKTOK_DISABLE_COMMENT', false),
                'disable_duet'         => Config::getBool('TIKTOK_DISABLE_DUET', false),
                'disable_stitch'       => Config::getBool('TIKTOK_DISABLE_STITCH', false),
            ],
            'source_info' => [
                'source'    => 'PULL_FROM_URL',
                'video_url' => '', // Will be overridden below if using URL upload
            ],
        ];

        $response = $this->http->post(self::API_BASE . '/post/publish/video/init/', [
            'json'    => $payload,
            'headers' => $this->authHeaders(),
        ]);

        return $this->parseInitResponse($response->getBody()->getContents());
    }

    /**
     * Initialize an inbox (draft) post and return [publishId, uploadUrl, chunkSize].
     *
     * @return array{string, string, int}
     */
    private function initInboxPost(): array
    {
        $payload = [
            'source_info' => [
                'source'           => 'FILE_UPLOAD',
                'video_size'       => 0,  // Will be overridden; TikTok requires size if known
                'chunk_size'       => 10 * 1024 * 1024, // 10 MB chunks
                'total_chunk_count' => 1,
            ],
        ];

        $response = $this->http->post(self::API_BASE . '/post/publish/inbox/video/init/', [
            'json'    => $payload,
            'headers' => $this->authHeaders(),
        ]);

        return $this->parseInitResponse($response->getBody()->getContents());
    }

    /**
     * @return array{string, string, int}
     */
    private function parseInitResponse(string $body): array
    {
        $data = json_decode($body, true);

        if (($data['error']['code'] ?? '') !== 'ok') {
            $this->fail("Init failed: " . json_encode($data['error'] ?? $data));
        }

        $publishId = $data['data']['publish_id']           ?? '';
        $uploadUrl = $data['data']['upload_url']           ?? '';
        $chunkSize = (int) ($data['data']['chunk_size']    ?? 10 * 1024 * 1024);

        if (empty($publishId) || empty($uploadUrl)) {
            $this->fail("Init response missing publish_id or upload_url. Body: {$body}");
        }

        return [$publishId, $uploadUrl, $chunkSize];
    }

    /**
     * Download video to temp file and upload in chunks.
     */
    private function uploadVideoChunked(string $uploadUrl, string $videoUrl, int $chunkSize): void
    {
        $this->log('Downloading video', ['source' => $videoUrl]);

        $tmpFile = tempnam(sys_get_temp_dir(), 'tt_upload_');

        try {
            $this->http->get($videoUrl, ['sink' => $tmpFile]);

            $fileSize = filesize($tmpFile);

            if (!$fileSize) {
                $this->fail("Downloaded video is empty.");
            }

            $this->log('Uploading video to TikTok', ['size_bytes' => $fileSize]);

            $totalChunks = (int) ceil($fileSize / $chunkSize);
            $fh          = fopen($tmpFile, 'rb');

            if (!$fh) {
                $this->fail("Cannot open temp file.");
            }

            for ($i = 0; $i < $totalChunks; $i++) {
                $chunk       = fread($fh, $chunkSize);
                $chunkLen    = strlen($chunk);
                $startByte   = $i * $chunkSize;
                $endByte     = $startByte + $chunkLen - 1;

                $response = $this->http->put($uploadUrl, [
                    'body'    => $chunk,
                    'headers' => [
                        'Content-Type'   => 'video/mp4',
                        'Content-Range'  => "bytes {$startByte}-{$endByte}/{$fileSize}",
                        'Content-Length' => (string) $chunkLen,
                    ],
                    'timeout' => 300,
                ]);

                $status = $response->getStatusCode();

                if (!in_array($status, [200, 201, 206])) {
                    $this->fail("Chunk upload failed (HTTP {$status}, chunk {$i}): " . $response->getBody()->getContents());
                }

                $this->log("Chunk {$i} uploaded", ['range' => "{$startByte}-{$endByte}/{$fileSize}"]);
            }

            fclose($fh);
        } finally {
            if (file_exists($tmpFile)) {
                unlink($tmpFile);
            }
        }
    }

    /**
     * Poll publish status until PUBLISH_COMPLETE.
     */
    private function pollPublishStatus(string $publishId): string
    {
        $maxPolls = 20;
        $interval = 10;

        for ($i = 1; $i <= $maxPolls; $i++) {
            sleep($interval);

            $response = $this->http->post(self::API_BASE . '/post/publish/status/fetch/', [
                'json'    => ['publish_id' => $publishId],
                'headers' => $this->authHeaders(),
            ]);

            $data   = json_decode($response->getBody()->getContents(), true);
            $status = $data['data']['status'] ?? 'UNKNOWN';

            $this->log("Publish status poll", ['attempt' => $i, 'status' => $status]);

            if ($status === 'PUBLISH_COMPLETE') {
                return $data['data']['publicaly_available_post_id'][0] ?? $publishId;
            }

            if (in_array($status, ['FAILED', 'PUBLISH_FAILED'], true)) {
                $reason = $data['data']['fail_reason'] ?? 'unknown';
                $this->fail("Publish failed with status '{$status}': {$reason}");
            }
        }

        $this->fail("Publish did not complete after {$maxPolls} polls for publish_id: {$publishId}");
    }

    /**
     * Check if this token has DIRECT_POST scope.
     */
    private function checkDirectPostPermission(): bool
    {
        $scopes = $this->token['scope'] ?? '';

        return str_contains($scopes, 'video.publish');
    }

    private function loadAndRefreshToken(): void
    {
        $this->token = $this->tokenManager->load($this->tokenPath);

        if ($this->tokenManager->isExpired($this->token)) {
            $this->log('Access token expired, refreshing...');
            $this->token = $this->tokenManager->refreshTikTokToken($this->token);
            $this->tokenManager->save($this->tokenPath, $this->token);
        }
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(): array
    {
        return ['Authorization' => 'Bearer ' . ($this->token['access_token'] ?? '')];
    }
}