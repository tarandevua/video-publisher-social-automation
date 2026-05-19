<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use Carbon\Carbon;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

/**
 * OAuth2 token manager.
 *
 * Stores access/refresh tokens as JSON files, checks expiry,
 * and handles refresh automatically before API calls.
 */
final class TokenManager
{
    private Client $http;

    public function __construct()
    {
        $this->http = new Client(['timeout' => 30]);
    }

    /**
     * Load a token file from disk.
     *
     * @return array<string, mixed>
     */
    public function load(string $tokenPath): array
    {
        if (!file_exists($tokenPath)) {
            throw new RuntimeException(
                "Token file not found at: {$tokenPath}. Run the OAuth authorization flow first."
            );
        }

        $raw     = file_get_contents($tokenPath);
        $decoded = json_decode($raw, true);

        if (!is_array($decoded)) {
            throw new RuntimeException("Token file is corrupt or invalid JSON: {$tokenPath}");
        }

        return $decoded;
    }

    /**
     * Persist a token array to disk.
     *
     * @param array<string, mixed> $token
     */
    public function save(string $tokenPath, array $token): void
    {
        $dir = dirname($tokenPath);

        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        file_put_contents($tokenPath, json_encode($token, JSON_PRETTY_PRINT));
        chmod($tokenPath, 0600); // restrict permissions

        Logger::debug('Token saved', ['path' => $tokenPath]);
    }

    /**
     * Check whether an access token is expired (or will expire in 60 seconds).
     *
     * @param array<string, mixed> $token
     */
    public function isExpired(array $token): bool
    {
        if (!isset($token['expires_at'])) {
            return false; // assume valid if no expiry info
        }

        return Carbon::now()->timestamp >= ((int) $token['expires_at'] - 60);
    }

    /**
     * Refresh a YouTube OAuth2 token using the Google token endpoint.
     *
     * @param  array<string, mixed> $token
     * @return array<string, mixed>
     */
    public function refreshYouTubeToken(array $token): array
    {
        if (!isset($token['refresh_token'])) {
            throw new RuntimeException("Cannot refresh YouTube token: no refresh_token present.");
        }

        Logger::info('Refreshing YouTube access token');

        try {
            $response = $this->http->post('https://oauth2.googleapis.com/token', [
                'form_params' => [
                    'client_id'     => Config::require('YOUTUBE_CLIENT_ID'),
                    'client_secret' => Config::require('YOUTUBE_CLIENT_SECRET'),
                    'refresh_token' => $token['refresh_token'],
                    'grant_type'    => 'refresh_token',
                ],
            ]);

            $refreshed = json_decode($response->getBody()->getContents(), true);

            $token['access_token'] = $refreshed['access_token'];
            $token['expires_at']   = Carbon::now()->timestamp + (int) ($refreshed['expires_in'] ?? 3600);

            Logger::info('YouTube token refreshed successfully');

            return $token;
        } catch (GuzzleException $e) {
            throw new RuntimeException("Failed to refresh YouTube token: " . $e->getMessage());
        }
    }

    /**
     * Refresh a TikTok access token.
     *
     * @param  array<string, mixed> $token
     * @return array<string, mixed>
     */
    public function refreshTikTokToken(array $token): array
    {
        if (!isset($token['refresh_token'])) {
            throw new RuntimeException("Cannot refresh TikTok token: no refresh_token present.");
        }

        Logger::info('Refreshing TikTok access token');

        try {
            $response = $this->http->post('https://open.tiktokapis.com/v2/oauth/token/', [
                'form_params' => [
                    'client_key'    => Config::require('TIKTOK_CLIENT_KEY'),
                    'client_secret' => Config::require('TIKTOK_CLIENT_SECRET'),
                    'grant_type'    => 'refresh_token',
                    'refresh_token' => $token['refresh_token'],
                ],
                'headers' => [
                    'Content-Type' => 'application/x-www-form-urlencoded',
                ],
            ]);

            $refreshed = json_decode($response->getBody()->getContents(), true);

            $token['access_token']  = $refreshed['data']['access_token'];
            $token['refresh_token'] = $refreshed['data']['refresh_token'];
            $token['expires_at']    = Carbon::now()->timestamp + (int) ($refreshed['data']['expires_in'] ?? 86400);

            Logger::info('TikTok token refreshed successfully');

            return $token;
        } catch (GuzzleException $e) {
            throw new RuntimeException("Failed to refresh TikTok token: " . $e->getMessage());
        }
    }
}
