#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * ============================================================
 * TikTok OAuth2 Authorization — Run Once
 * ============================================================
 *
 * TikTok requires a redirect_uri that matches your registered app.
 * For local/server use, set redirect_uri to a URL you control,
 * capture the ?code= param, and paste it below.
 *
 * Usage:
 *   php auth/tiktok_auth.php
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

$clientKey    = Config::require('TIKTOK_CLIENT_KEY');
$clientSecret = Config::require('TIKTOK_CLIENT_SECRET');
$tokenPath    = Config::getString('TIKTOK_TOKEN_PATH', 'storage/tiktok_token.json');
$redirectUri  = 'https://your-server.com/tiktok/callback'; // Change to your server

$scopes = 'user.info.basic,video.publish,video.upload';

$state   = bin2hex(random_bytes(16));
$authUrl = "https://www.tiktok.com/v2/auth/authorize/"
    . "?client_key={$clientKey}"
    . "&response_type=code"
    . "&scope=" . urlencode($scopes)
    . "&redirect_uri=" . urlencode($redirectUri)
    . "&state={$state}";

echo "\n";
echo "══════════════════════════════════════════════════════\n";
echo "  TikTok OAuth2 Authorization\n";
echo "══════════════════════════════════════════════════════\n\n";
echo "IMPORTANT: Your TikTok app's redirect_uri must be set to:\n";
echo "   {$redirectUri}\n\n";
echo "1. Open this URL in your browser:\n\n";
echo "   {$authUrl}\n\n";
echo "2. Authorize the app.\n";
echo "3. You'll be redirected to: {$redirectUri}?code=XXXX&state={$state}\n";
echo "4. Copy the 'code' value from the URL.\n\n";
echo "Enter the authorization code: ";
$code = trim(fgets(STDIN));

if (empty($code)) {
    fwrite(STDERR, "No code provided. Exiting.\n");
    exit(1);
}

$http = new Client();

try {
    $response = $http->post('https://open.tiktokapis.com/v2/oauth/token/', [
        'form_params' => [
            'client_key'    => $clientKey,
            'client_secret' => $clientSecret,
            'code'          => $code,
            'grant_type'    => 'authorization_code',
            'redirect_uri'  => $redirectUri,
        ],
        'headers' => [
            'Content-Type' => 'application/x-www-form-urlencoded',
        ],
    ]);

    $body = json_decode($response->getBody()->getContents(), true);

    if (($body['error']['code'] ?? '') !== 'ok') {
        fwrite(STDERR, "Token exchange failed: " . json_encode($body['error']) . "\n");
        exit(1);
    }

    $tokenData = $body['data'];
    $tokenData['expires_at'] = Carbon::now()->timestamp + (int) ($tokenData['expires_in'] ?? 86400);
    $tokenData['scope']      = $scopes;

    $tokenManager = new TokenManager();
    $tokenManager->save($tokenPath, $tokenData);

    echo "\n✅ Token saved to: {$tokenPath}\n";
    echo "   Scope: {$scopes}\n";
    echo "   Access token expires: " . Carbon::createFromTimestamp($tokenData['expires_at'])->toDateTimeString() . "\n";
    echo "   Refresh token present: " . (isset($tokenData['refresh_token']) ? 'yes ✅' : 'no ❌') . "\n\n";

    $hasDirectPost = str_contains($scopes, 'video.publish');
    echo "   Direct post capable: " . ($hasDirectPost ? 'YES ✅' : 'NO — videos will go to drafts') . "\n\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Error: " . $e->getMessage() . "\n");
    exit(1);
}
