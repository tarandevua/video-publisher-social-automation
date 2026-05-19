# 🎬 Video Publisher — PHP Social Media Automation

Production-ready PHP 8.2 automation system that publishes short-form videos to **Instagram Reels**, **YouTube Shorts**, and **TikTok** via official APIs. Runs daily via cron with zero manual intervention after setup.

---

## Table of Contents

1. [Architecture Overview](#architecture-overview)
2. [File Tree](#file-tree)
3. [Requirements](#requirements)
4. [Installation](#installation)
5. [API Credential Setup](#api-credential-setup)
   - [Instagram Graph API](#instagram-graph-api)
   - [YouTube Data API v3](#youtube-data-api-v3)
   - [TikTok Content Posting API](#tiktok-content-posting-api)
6. [Configuration (.env)](#configuration-env)
7. [Content Database (posts.json)](#content-database-postsjson)
8. [OAuth2 Setup](#oauth2-setup)
9. [Cron Setup](#cron-setup)
10. [CLI Usage](#cli-usage)
11. [Docker Deployment](#docker-deployment)
12. [Dry Run Mode](#dry-run-mode)
13. [Telegram Notifications](#telegram-notifications)
14. [Error Handling & Logs](#error-handling--logs)
15. [TikTok API Limitations](#tiktok-api-limitations)
16. [Example JSON After Posting](#example-json-after-posting)
17. [Security Notes](#security-notes)
18. [Extending with New Platforms](#extending-with-new-platforms)

---

## Architecture Overview

```
cron.php  ──►  PublisherService
                  │
                  ├── ContentRepository  (reads/writes storage/posts.json)
                  │
                  ├── PlatformFactory    (resolves platform by name)
                  │     ├── InstagramPlatform  (Graph API v19)
                  │     ├── YouTubePlatform    (Data API v3 + OAuth2)
                  │     └── TikTokPlatform     (Content Posting API v2)
                  │
                  ├── RetryService       (exponential backoff)
                  ├── TokenManager       (OAuth2 token refresh)
                  ├── TelegramNotifier   (optional alerts)
                  └── Logger             (Monolog JSON + rotation)
```

**Key design decisions:**
- Each platform is fully isolated — one failure never blocks others
- File locking prevents overlapping cron runs
- Atomic JSON writes prevent corruption on failure
- Idempotent: already-posted items are skipped on re-run
- Dry-run mode makes safe testing trivial

---

## File Tree

```
video-publisher/
├── app/
│   ├── Config/
│   │   └── Config.php              # Typed config accessor
│   ├── Platforms/
│   │   ├── PlatformInterface.php   # Contract for all platforms
│   │   ├── AbstractPlatform.php    # Shared HTTP client + helpers
│   │   ├── PlatformFactory.php     # Platform registry + instantiation
│   │   ├── InstagramPlatform.php   # Instagram Graph API Reels upload
│   │   ├── YouTubePlatform.php     # YouTube Data API v3 Shorts upload
│   │   └── TikTokPlatform.php      # TikTok Content Posting API
│   ├── Repositories/
│   │   └── ContentRepository.php  # JSON database with locking
│   └── Services/
│       ├── Logger.php              # Monolog JSON structured logger
│       ├── PublisherService.php    # Main orchestrator
│       ├── RetryService.php        # Exponential backoff
│       ├── TelegramNotifier.php    # Optional Telegram alerts
│       └── TokenManager.php        # OAuth2 token load/save/refresh
├── auth/
│   ├── youtube_auth.php            # One-time YouTube OAuth2 flow
│   └── tiktok_auth.php             # One-time TikTok OAuth2 flow
├── storage/
│   ├── posts.json                  # Content database
│   ├── youtube_token.json          # Created after auth (gitignored)
│   ├── tiktok_token.json           # Created after auth (gitignored)
│   └── logs/
│       └── publisher-YYYY-MM-DD.log
├── cron.php                        # CLI entry point
├── composer.json
├── .env.example
├── .env                            # Your secrets (gitignored)
├── Dockerfile
├── docker-compose.yml
└── README.md
```

---

## Requirements

- PHP 8.2+
- Composer 2.x
- Linux (Ubuntu 20.04+ / Debian 11+)
- `curl`, `mbstring`, `zip`, `openssl` PHP extensions
- Internet access from the server

---

## Installation

```bash
# 1. Clone or upload the project
git clone https://github.com/yourrepo/video-publisher.git /var/www/publisher
cd /var/www/publisher

# 2. Install PHP dependencies
composer install --no-dev --optimize-autoloader

# 3. Copy and fill in .env
cp .env.example .env
nano .env

# 4. Create storage directories
mkdir -p storage/logs
chmod 755 storage storage/logs

# 5. Make entry point executable
chmod +x cron.php
```

---

## API Credential Setup

### Instagram Graph API

**Requirements:** Facebook Developer account, Instagram Business or Creator account.

1. Go to [developers.facebook.com](https://developers.facebook.com/) → Create App → Business type
2. Add the **Instagram Graph API** product
3. Add your Instagram Business account under **Instagram > API setup**
4. Generate a **long-lived access token** (valid 60 days, can be renewed):
   ```
   GET https://graph.facebook.com/v19.0/oauth/access_token
     ?grant_type=fb_exchange_token
     &client_id={app_id}
     &client_secret={app_secret}
     &fb_exchange_token={short_lived_token}
   ```
5. Find your **Instagram Account ID**:
   ```
   GET https://graph.facebook.com/v19.0/me/accounts?access_token={token}
   ```
   Then:
   ```
   GET https://graph.facebook.com/v19.0/{page_id}?fields=instagram_business_account&access_token={token}
   ```

6. Required scopes: `instagram_basic`, `instagram_content_publish`, `pages_read_engagement`

Set in `.env`:
```ini
INSTAGRAM_ACCOUNT_ID=17841400123456789
INSTAGRAM_ACCESS_TOKEN=EAAxxxxxxxxxxxxxxxxx
```

> ⚠️ **Token refresh:** Instagram long-lived tokens expire in 60 days. Set a cron job or calendar reminder to refresh them. A token refresh endpoint exists: `GET /refresh_access_token?grant_type=ig_refresh_token&access_token={token}`

---

### YouTube Data API v3

1. Go to [Google Cloud Console](https://console.cloud.google.com/)
2. Create a new project (or use existing)
3. Enable the **YouTube Data API v3**
4. Create **OAuth 2.0 Credentials** → Desktop App type
5. Download the client secret JSON (you only need `client_id` and `client_secret`)

Set in `.env`:
```ini
YOUTUBE_CLIENT_ID=123456789-abc.apps.googleusercontent.com
YOUTUBE_CLIENT_SECRET=GOCSPX-xxxxxxxxxxxxx
YOUTUBE_TOKEN_PATH=storage/youtube_token.json
```

Then run the OAuth2 authorization (once):
```bash
php auth/youtube_auth.php
```

**Making videos appear as Shorts:** YouTube automatically categorizes videos as Shorts if they are:
- ≤ 60 seconds long
- Vertical aspect ratio (9:16, i.e. portrait orientation)
- No special API parameter needed

---

### TikTok Content Posting API

1. Go to [TikTok for Developers](https://developers.tiktok.com/)
2. Create an app → Apply for **Content Posting API** product
3. Add redirect URI (must match exactly in your app settings)
4. Submit for review (approval can take 1–5 business days)

Set in `.env`:
```ini
TIKTOK_CLIENT_KEY=awxxxxxxxxxxxx
TIKTOK_CLIENT_SECRET=xxxxxxxxxxxxxxxxxxxxxxxx
TIKTOK_TOKEN_PATH=storage/tiktok_token.json
TIKTOK_PRIVACY_LEVEL=PUBLIC_TO_EVERYONE
```

Run OAuth2 auth (once):
```bash
php auth/tiktok_auth.php
```

> See [TikTok API Limitations](#tiktok-api-limitations) for details on `DIRECT_POST` vs `INBOX` mode.

---

## Configuration (.env)

| Variable | Required | Description |
|---|---|---|
| `APP_TIMEZONE` | No | Default: `UTC`. Set your server's timezone |
| `DRY_RUN` | No | `true` to simulate without API calls |
| `CONTENT_DB_PATH` | No | Path to posts.json. Default: `storage/posts.json` |
| `LOG_DIR` | No | Log directory. Default: `storage/logs` |
| `INSTAGRAM_ACCOUNT_ID` | ✅ | Your IG Business account ID |
| `INSTAGRAM_ACCESS_TOKEN` | ✅ | Long-lived user access token |
| `INSTAGRAM_POLL_INTERVAL` | No | Seconds between container status polls (default: 20) |
| `YOUTUBE_CLIENT_ID` | ✅ | Google OAuth2 client ID |
| `YOUTUBE_CLIENT_SECRET` | ✅ | Google OAuth2 client secret |
| `YOUTUBE_TOKEN_PATH` | No | Where to store the YouTube token file |
| `YOUTUBE_PRIVACY_STATUS` | No | `public` / `unlisted` / `private` |
| `TIKTOK_CLIENT_KEY` | ✅ | TikTok app client key |
| `TIKTOK_CLIENT_SECRET` | ✅ | TikTok app client secret |
| `TIKTOK_TOKEN_PATH` | No | Where to store the TikTok token file |
| `RETRY_MAX_ATTEMPTS` | No | Max retry attempts (default: 3) |
| `RETRY_BASE_DELAY_SECONDS` | No | Initial retry delay in seconds (default: 5) |
| `TELEGRAM_ENABLED` | No | `true` to enable Telegram notifications |
| `TELEGRAM_BOT_TOKEN` | Cond. | Required if `TELEGRAM_ENABLED=true` |
| `TELEGRAM_CHAT_ID` | Cond. | Required if `TELEGRAM_ENABLED=true` |

---

## Content Database (posts.json)

Each entry represents one piece of content to publish:

```json
{
    "id": 1,
    "date": "2026-05-18",
    "video_url": "https://cdn.example.com/videos/video1.mp4",
    "caption": "Morning motivation 🔥",
    "hashtags": ["#motivation", "#mindset", "#success"],
    "platforms": ["instagram", "youtube", "tiktok"],
    "posted": {
        "instagram": false,
        "youtube": false,
        "tiktok": false
    },
    "thumbnail_url": "https://cdn.example.com/thumbs/thumb1.jpg"
}
```

| Field | Required | Notes |
|---|---|---|
| `id` | ✅ | Unique integer |
| `date` | ✅ | ISO date `YYYY-MM-DD` |
| `video_url` | ✅ | Publicly accessible HTTPS URL |
| `caption` | ✅ | Video description text |
| `hashtags` | No | Array of `#tag` strings |
| `platforms` | ✅ | Which platforms to post to |
| `posted` | ✅ | Boolean per platform (prevents duplicate posts) |
| `thumbnail_url` | No | Optional thumbnail (used where supported) |

---

## OAuth2 Setup

### YouTube (one-time)

```bash
php auth/youtube_auth.php
```

You'll be prompted to visit a Google URL, authorize, and paste the code. Token is saved to `storage/youtube_token.json`.

### TikTok (one-time)

```bash
php auth/tiktok_auth.php
```

You'll need to visit the TikTok authorization URL, approve the app, then paste the `code` from the redirect URL.

---

## Cron Setup

Add to crontab (`crontab -e`):

```bash
# Run daily at 10:00 AM server time
0 10 * * * cd /var/www/publisher && php cron.php >> /var/log/publisher-cron.log 2>&1

# Optional: only post to Instagram at 9 AM, YouTube at noon
0 9  * * * cd /var/www/publisher && php cron.php --platform=instagram >> /var/log/publisher.log 2>&1
0 12 * * * cd /var/www/publisher && php cron.php --platform=youtube >> /var/log/publisher.log 2>&1
```

**Recommended:** Set the timezone in `.env` to your desired posting timezone:
```ini
APP_TIMEZONE=America/New_York
```

---

## CLI Usage

```bash
# Publish all due today (all platforms)
php cron.php

# Only post to Instagram
php cron.php --platform=instagram

# Post to YouTube and TikTok only
php cron.php --platform=youtube,tiktok

# Simulate without making any API calls
php cron.php --dry-run

# Validate all credentials
php cron.php --validate

# Validate specific platform credentials
php cron.php --validate --platform=instagram

# Show help
php cron.php --help
```

---

## Docker Deployment

```bash
# Build image
docker build -t video-publisher .

# Copy .env
cp .env.example .env && nano .env

# Run once (publish today's content)
docker run --rm --env-file .env \
  -v $(pwd)/storage:/app/storage \
  video-publisher

# Run with cron scheduler
docker compose up -d cron

# Validate credentials
docker compose --profile tools run --rm validate

# Dry run
docker compose --profile tools run --rm dry-run
```

---

## Dry Run Mode

Activate with `--dry-run` flag or `DRY_RUN=true` in `.env`:

```bash
php cron.php --dry-run
```

In dry-run mode:
- All API calls are **skipped**
- Fake post IDs are returned (`dry_run_instagram_1`, etc.)
- JSON database is **not modified**
- Logs show `DRY RUN` prefix

---

## Telegram Notifications

1. Create a Telegram bot via [@BotFather](https://t.me/BotFather)
2. Send a message to your bot, then get your chat ID:
   ```
   https://api.telegram.org/bot{YOUR_BOT_TOKEN}/getUpdates
   ```
3. Set in `.env`:
   ```ini
   TELEGRAM_ENABLED=true
   TELEGRAM_BOT_TOKEN=1234567890:ABCxxxxxxxxxxxxxxxxxxxxx
   TELEGRAM_CHAT_ID=123456789
   ```

You'll receive:
- ✅ Success notifications per platform post
- ❌ Failure alerts with error details
- 📊 Daily summary at the end of each run

---

## Error Handling & Logs

Logs are stored in `storage/logs/publisher-YYYY-MM-DD.log` (30-day rotation).

Each log entry is structured JSON:

```json
{
  "message": "[instagram] Published successfully",
  "context": {
    "platform": "instagram",
    "content_id": 1,
    "post_id": "17986276341854972"
  },
  "level": 200,
  "level_name": "INFO",
  "channel": "video-publisher",
  "datetime": "2026-05-18T10:00:43+00:00"
}
```

**Retry behavior:** All API calls are wrapped in `RetryService` with exponential backoff:
- Attempt 1: immediate
- Attempt 2: wait 5s
- Attempt 3: wait 10s
- After all attempts: exception is caught, error is logged, platform is marked failed, next platform proceeds.

**Idempotency:** If the cron job is re-run (e.g. after a crash), only non-posted platforms are retried. Already-posted ones are skipped.

---

## TikTok API Limitations

| Capability | Status |
|---|---|
| Upload video to drafts (Inbox mode) | ✅ Available with basic approval |
| Direct post without user action | ⚠️ Requires `video.publish` scope + API review approval |
| Schedule posts via API | ❌ Not supported in official API |
| Post on behalf of any user | ❌ OAuth required per account |

**What happens if you don't have `DIRECT_POST` approval:**

The system automatically falls back to **Inbox mode**. The video is uploaded and placed in the TikTok user's app inbox/drafts. The account owner then taps "Post" from the TikTok app. This is the safest compliant option while waiting for approval.

**To apply for Direct Post access:**
1. Complete your TikTok Developer app profile
2. Add 10+ test users
3. Submit for Content Posting API review at [developers.tiktok.com](https://developers.tiktok.com)

---

## Example JSON After Posting

After a successful run, `posts.json` is updated:

```json
{
    "id": 1,
    "date": "2026-05-18",
    "video_url": "https://cdn.example.com/videos/morning-motivation.mp4",
    "caption": "Morning motivation 🔥",
    "hashtags": ["#motivation", "#mindset", "#success"],
    "platforms": ["instagram", "youtube", "tiktok"],
    "posted": {
        "instagram": true,
        "youtube": true,
        "tiktok": true
    },
    "post_ids": {
        "instagram": "17986276341854972",
        "youtube": "dQw4w9WgXcQ",
        "tiktok": "7305234567890123456"
    },
    "posted_at": {
        "instagram": "2026-05-18T10:00:43+00:00",
        "youtube":   "2026-05-18T10:01:12+00:00",
        "tiktok":    "2026-05-18T10:02:05+00:00"
    }
}
```

On partial failure, `errors` key is added:
```json
"errors": {
    "tiktok": [
        {
            "time": "2026-05-18T10:02:05+00:00",
            "message": "[tiktok] Init failed: access_token_invalid"
        }
    ]
}
```

---

## Security Notes

- Never commit `.env`, `youtube_token.json`, or `tiktok_token.json` to Git
- Add them to `.gitignore`:
  ```
  .env
  storage/*.json
  storage/logs/
  ```
- Token files are stored with `chmod 600` (owner read/write only)
- All secrets come from environment variables — zero hardcoded credentials
- URLs in `posts.json` are validated with `FILTER_VALIDATE_URL` before use
- File locking prevents concurrent cron process interference

---

## Extending with New Platforms

1. Create `app/Platforms/SnapchatPlatform.php` implementing `PlatformInterface`
2. Register it in `PlatformFactory`:
   ```php
   private static array $registry = [
       'instagram' => InstagramPlatform::class,
       'youtube'   => YouTubePlatform::class,
       'tiktok'    => TikTokPlatform::class,
       'snapchat'  => SnapchatPlatform::class, // ← add here
   ];
   ```
3. Add platform credentials to `.env.example` and `.env`
4. Add `"snapchat": false` to the `posted` field in `posts.json` entries

That's it. No other files need to change.
