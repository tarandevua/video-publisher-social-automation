<?php

declare(strict_types=1);

namespace App\Platforms;

interface PlatformInterface
{
    public function publish(array $content): string;
    public function getName(): string;
    public function validateCredentials(): bool;
}
