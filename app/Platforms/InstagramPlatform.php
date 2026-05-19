<?php

declare(strict_types=1);

namespace App\Platforms;

use App\Config\Config;
use App\Services\Logger;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

/**
 * Instagram Reels uploader using the Instagram Graph API.
 *
 * Flow:
 *  1. POST /containers — create a media container with the video URL
 *  2. Poll GET /{container_id}?fields=status_code until FINISHED
 *  3. POST /media_publish — publish the container
 *
 * Docs: https://developers.facebook.com/docs/instagram-api/reference/ig-user/media
 */
final class InstagramPlatform extends AbstractPlatform
{
    private const API_BASE    = 'https://graph.facebook.com/v19.0';
    private const MEDIA_TYPE  = 'REELS';

    private string $accountId;
    private string $accessToken;
    private int    $pollInterval;
    private int    $pollMaxAttempts;

    public function __construct()
    {
        parent::__construct();

        $this->accountId      = Config::require('INSTAGRAM_ACCOUNT_ID');
        $this->accessToken    = Config::require('INSTAGRAM_ACCESS_TOKEN');
        $this->pollInterval   = Config::getInt('INSTAGRAM_POLL_INTERVAL', 20);
        $this->pollMaxAttempts = Config::getInt('INSTAGRAM_POLL_MAX_ATTEMPTS', 15);
    }

    public function getName(): string
    {
        return 'instagram';
    }

    public function validateCredentials(): bool
    {
        try {
            $response = $this->http->get(self::API_BASE . "/{$this->accountId}", [
                'query' => [
                    'fields'       => 'id,name,username',
                    'access_token' => $this->accessToken,
                ],
            ]);

            $data = $this->decode($response->getBody()->getContents());

            if (isset($data['error'])) {
                $this->logError('Credential validation failed', ['error' => $data['error']]);

                return false;
            }

            $this->log('Credentials valid', ['username' => $data['username'] ?? 'unknown']);

            return true;
        } catch (GuzzleException $e) {
            $this->logError('Credential validation HTTP error', ['error' => $e->getMessage()]);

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

            return 'dry_run_instagram_' . $content['id'];
        }

        $caption = $this->buildCaption($content);
        $videoUrl = $content['video_url'];

        $this->log('Creating media container', [
            'content_id' => $content['id'],
            'video_url'  => $videoUrl,
        ]);

        // Step 1: Create media container
        $containerId = $this->retry->execute(
            fn () => $this->createContainer($videoUrl, $caption),
            'instagram_create_container'
        );

        $this->log('Container created', ['container_id' => $containerId]);

        // Step 2: Poll container until FINISHED
        $this->pollUntilReady($containerId);

        // Step 3: Publish the container
        $postId = $this->retry->execute(
            fn () => $this->publishContainer($containerId),
            'instagram_publish_container'
        );

        $this->log('Published successfully', ['post_id' => $postId, 'container_id' => $containerId]);

        return (string) $postId;
    }

    /**
     * Step 1: Create a Reels media container.
     */
    private function createContainer(string $videoUrl, string $caption): string
    {
        $response = $this->http->post(self::API_BASE . "/{$this->accountId}/media", [
            'query' => [
                'media_type'   => self::MEDIA_TYPE,
                'video_url'    => $videoUrl,
                'caption'      => $caption,
                'access_token' => $this->accessToken,
            ],
        ]);

        $body = $response->getBody()->getContents();
        $data = $this->decode($body);

        $this->assertNoError($data, 'create container');

        if (empty($data['id'])) {
            $this->fail("No container ID returned. Response: {$body}");
        }

        return (string) $data['id'];
    }

    /**
     * Step 2: Poll container status until FINISHED or ERROR.
     */
    private function pollUntilReady(string $containerId): void
    {
        $this->log("Polling container status", ['container_id' => $containerId]);

        for ($attempt = 1; $attempt <= $this->pollMaxAttempts; $attempt++) {
            sleep($this->pollInterval);

            $response = $this->http->get(self::API_BASE . "/{$containerId}", [
                'query' => [
                    'fields'       => 'status_code,status',
                    'access_token' => $this->accessToken,
                ],
            ]);

            $data = $this->decode($response->getBody()->getContents());
            $this->assertNoError($data, 'poll container');

            $statusCode = $data['status_code'] ?? 'UNKNOWN';

            $this->log("Container status poll", [
                'attempt'     => $attempt,
                'status_code' => $statusCode,
                'status'      => $data['status'] ?? '',
            ]);

            match ($statusCode) {
                'FINISHED'      => null, // will break out below
                'ERROR'         => $this->fail("Container processing failed: " . json_encode($data)),
                'EXPIRED'       => $this->fail("Container expired before publishing."),
                'IN_PROGRESS',
                'PUBLISHED'     => null, // continue polling
                default         => null, // keep polling
            };

            if ($statusCode === 'FINISHED') {
                $this->log("Container ready for publishing", ['container_id' => $containerId]);

                return;
            }
        }

        $this->fail("Container never reached FINISHED status after {$this->pollMaxAttempts} polls.");
    }

    /**
     * Step 3: Publish the ready container.
     */
    private function publishContainer(string $containerId): string
    {
        $response = $this->http->post(self::API_BASE . "/{$this->accountId}/media_publish", [
            'query' => [
                'creation_id'  => $containerId,
                'access_token' => $this->accessToken,
            ],
        ]);

        $data = $this->decode($response->getBody()->getContents());
        $this->assertNoError($data, 'publish container');

        if (empty($data['id'])) {
            $this->fail("Publish response missing post ID.");
        }

        return (string) $data['id'];
    }

    /**
     * @param  array<string, mixed> $data
     */
    private function assertNoError(array $data, string $step): void
    {
        if (isset($data['error'])) {
            $code    = $data['error']['code']    ?? 'unknown';
            $message = $data['error']['message'] ?? 'Unknown error';

            $this->fail("API error at '{$step}' (code {$code}): {$message}");
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $json): array
    {
        $data = json_decode($json, true);

        if (!is_array($data)) {
            $this->fail("Failed to decode API response: {$json}");
        }

        return $data;
    }
}