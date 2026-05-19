<?php

declare(strict_types=1);

namespace App\Platforms;

use App\Config\Config;
use App\Services\Logger;
use App\Services\TokenManager;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

/**
 * YouTube Shorts uploader via YouTube Data API v3.
 *
 * OAuth2 flow:
 *   1. Run `php auth/youtube_auth.php` to authorize and save token
 *   2. This class loads the token, refreshes if expired, and uploads
 *
 * A video becomes a Short automatically if it is ≤60 seconds vertical
 * (aspect ratio < 1.0). No special API flag is needed.
 *
 * Docs: https://developers.google.com/youtube/v3/docs/videos/insert
 */
final class YouTubePlatform extends AbstractPlatform
{
    private const UPLOAD_URL = 'https://www.googleapis.com/upload/youtube/v3/videos';
    private const API_BASE   = 'https://www.googleapis.com/youtube/v3';

    private TokenManager $tokenManager;
    private string $tokenPath;

    /** @var array<string, mixed> */
    private array $token = [];

    public function __construct()
    {
        parent::__construct();

        $this->tokenManager = new TokenManager();
        $this->tokenPath    = Config::getString('YOUTUBE_TOKEN_PATH', 'storage/youtube_token.json');
    }

    public function getName(): string
    {
        return 'youtube';
    }

    public function validateCredentials(): bool
    {
        try {
            $this->loadAndRefreshToken();

            $response = $this->http->get(self::API_BASE . '/channels', [
                'query'   => ['part' => 'snippet', 'mine' => 'true'],
                'headers' => $this->authHeaders(),
            ]);

            $data = json_decode($response->getBody()->getContents(), true);

            if (isset($data['error'])) {
                $this->logError('Credential validation failed', ['error' => $data['error']]);

                return false;
            }

            $channelTitle = $data['items'][0]['snippet']['title'] ?? 'unknown';
            $this->log('Credentials valid', ['channel' => $channelTitle]);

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

            return 'dry_run_youtube_' . $content['id'];
        }

        $this->loadAndRefreshToken();

        $title       = $this->buildTitle($content);
        $description = $this->buildCaption($content);
        $tags        = $this->extractTags($content);
        $privacy     = Config::getString('YOUTUBE_PRIVACY_STATUS', 'public');
        $categoryId  = Config::getString('YOUTUBE_CATEGORY_ID', '22');

        $this->log('Starting resumable upload', [
            'content_id' => $content['id'],
            'title'      => $title,
        ]);

        // Step 1: Initiate resumable upload session
        $uploadUrl = $this->retry->execute(
            fn () => $this->initiateResumableUpload($title, $description, $tags, $privacy, $categoryId),
            'youtube_initiate_upload'
        );

        // Step 2: Stream video content
        $videoId = $this->retry->execute(
            fn () => $this->streamVideo($uploadUrl, $content['video_url']),
            'youtube_stream_video'
        );

        $this->log('Published successfully', ['video_id' => $videoId]);

        return $videoId;
    }

    /**
     * Step 1: Initiate a YouTube resumable upload and return the session URI.
     *
     * @param string[] $tags
     */
    private function initiateResumableUpload(
        string $title,
        string $description,
        array  $tags,
        string $privacy,
        string $categoryId,
    ): string {
        $metadata = [
            'snippet' => [
                'title'       => $title,
                'description' => $description,
                'tags'        => $tags,
                'categoryId'  => $categoryId,
            ],
            'status' => [
                'privacyStatus'          => $privacy,
                'selfDeclaredMadeForKids' => false,
            ],
        ];

        $response = $this->http->post(self::UPLOAD_URL, [
            'query' => [
                'uploadType' => 'resumable',
                'part'       => 'snippet,status',
            ],
            'headers' => array_merge($this->authHeaders(), [
                'Content-Type'           => 'application/json; charset=UTF-8',
                'X-Upload-Content-Type'  => 'video/mp4',
            ]),
            'body' => json_encode($metadata),
        ]);

        $statusCode = $response->getStatusCode();

        if ($statusCode !== 200) {
            $this->fail("Failed to initiate upload (HTTP {$statusCode}): " . $response->getBody()->getContents());
        }

        $uploadUri = $response->getHeaderLine('Location');

        if (empty($uploadUri)) {
            $this->fail("No Location header in resumable upload response.");
        }

        $this->log('Resumable upload session created', ['session_uri' => substr($uploadUri, 0, 80) . '...']);

        return $uploadUri;
    }

    /**
     * Step 2: Download video from URL and stream it to YouTube.
     */
    private function streamVideo(string $uploadUrl, string $videoUrl): string
    {
        $this->log('Downloading video for upload', ['source' => $videoUrl]);

        // Download to temp file to know the content length
        $tmpFile = tempnam(sys_get_temp_dir(), 'yt_upload_');

        try {
            $this->http->get($videoUrl, ['sink' => $tmpFile]);

            $fileSize = filesize($tmpFile);

            if ($fileSize === false || $fileSize === 0) {
                $this->fail("Downloaded video file is empty or unreadable.");
            }

            $this->log('Video downloaded', ['size_bytes' => $fileSize, 'tmp' => $tmpFile]);

            // Stream to YouTube
            $fh = fopen($tmpFile, 'rb');

            if (!$fh) {
                $this->fail("Cannot open temp video file for reading.");
            }

            $response = $this->http->put($uploadUrl, [
                'body'    => $fh,
                'headers' => [
                    'Content-Type'   => 'video/mp4',
                    'Content-Length' => (string) $fileSize,
                ],
                'timeout' => 600, // 10 min for large videos
            ]);

            fclose($fh);

            $statusCode = $response->getStatusCode();

            // YouTube returns 200 or 201 on success
            if (!in_array($statusCode, [200, 201])) {
                $this->fail("Video upload failed (HTTP {$statusCode}): " . $response->getBody()->getContents());
            }

            $data = json_decode($response->getBody()->getContents(), true);

            if (empty($data['id'])) {
                $this->fail("Upload response missing video ID.");
            }

            return (string) $data['id'];
        } finally {
            if (file_exists($tmpFile)) {
                unlink($tmpFile);
            }
        }
    }

    private function loadAndRefreshToken(): void
    {
        $this->token = $this->tokenManager->load($this->tokenPath);

        if ($this->tokenManager->isExpired($this->token)) {
            $this->log('Access token expired, refreshing...');
            $this->token = $this->tokenManager->refreshYouTubeToken($this->token);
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