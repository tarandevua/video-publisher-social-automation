#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * ============================================================
 * YouTube OAuth2 Authorization — Run Once
 * ============================================================
 *
 * Run this script ONCE from the terminal to authorize your
 * YouTube account and save the OAuth2 token to disk.
 *
 * Usage:
 *   php auth/youtube_auth.php
 *
 * After running, the cron job will refresh tokens automatically.
 * ============================================================
 */

$rootPath = dirname(__DIR__);
chdir($rootPath);

require $rootPath . '/vendor/autoload.php';

use App\Config\Config;
use App\Services\TokenManager;
use Carbon\Carbon;
use GuzzleHttp\Client;

Config::load($rootPath);

$clientId = Config::require('YOUTUBE_CLIENT_ID');
$clientSecret = Config::require('YOUTUBE_CLIENT_SECRET');
$tokenPath = Config::getString('YOUTUBE_TOKEN_PATH', 'storage/youtube_token.json');

// Build authorization URL
$scopes = urlencode('https://www.googleapis.com/auth/youtube.upload https://www.googleapis.com/auth/youtube.readonly');
$authUrl = "https://accounts.google.com/o/oauth2/v2/auth"
    . "?client_id={$clientId}"
    . "&redirect_uri=http://localhost"
    . "&response_type=code"
    . "&scope={$scopes}"
    . "&access_type=offline"
    . "&prompt=consent";

echo "\n";
echo "══════════════════════════════════════════════════════\n";
echo "  YouTube OAuth2 Authorization\n";
echo "══════════════════════════════════════════════════════\n\n";
echo "1. Open this URL in your browser:\n\n";
echo "   {$authUrl}\n\n";
echo "2. Authorize access and copy the authorization code.\n\n";
echo "Enter the authorization code: ";
$code = trim(fgets(STDIN));

if (empty($code)) {
    fwrite(STDERR, "No code provided. Exiting.\n");
    exit(1);
}

// Exchange code for tokens
$http = new Client();

try {
    $response = $http->post('https://oauth2.googleapis.com/token', [
        'form_params' => [
            'code' => $code,
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'redirect_uri' => 'http://localhost',
            'grant_type' => 'authorization_code',
        ],
    ]);

    $token = json_decode($response->getBody()->getContents(), true);

    if (isset($token['error'])) {
        fwrite(STDERR, "Token exchange failed: " . $token['error_description'] . "\n");
        exit(1);
    }

    // Add expiry timestamp
    $token['expires_at'] = Carbon::now()->timestamp + (int) ($token['expires_in'] ?? 3600);

    $tokenManager = new TokenManager();
    $tokenManager->save($tokenPath, $token);

    echo "\n✅ Token saved to: {$tokenPath}\n";
    echo "   Access token expires: " . Carbon::createFromTimestamp($token['expires_at'])->toDateTimeString() . "\n";
    echo "   Refresh token: " . (isset($token['refresh_token']) ? 'present ✅' : 'MISSING ❌') . "\n\n";
    echo "You're all set! The cron job will handle token refresh automatically.\n\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Error: " . $e->getMessage() . "\n");
    exit(1);
}
