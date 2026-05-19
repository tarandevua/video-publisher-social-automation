<?php

declare(strict_types=1);

namespace App\Platforms;

use RuntimeException;

/**
 * Factory that instantiates and returns platform adapters by name.
 * Add new platforms here to extend the system.
 */
final class PlatformFactory
{
    /** @var array<string, class-string<PlatformInterface>> */
    private static array $registry = [
        'instagram' => InstagramPlatform::class,
        'youtube'   => YouTubePlatform::class,
        'tiktok'    => TikTokPlatform::class,
    ];

    public static function make(string $name): PlatformInterface
    {
        $name = strtolower(trim($name));

        if (!array_key_exists($name, self::$registry)) {
            throw new RuntimeException(
                "Unknown platform '{$name}'. Available: " . implode(', ', array_keys(self::$registry))
            );
        }

        return new (self::$registry[$name])();
    }

    /**
     * @return string[]
     */
    public static function supportedPlatforms(): array
    {
        return array_keys(self::$registry);
    }
}
