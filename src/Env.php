<?php

declare(strict_types=1);

namespace TiborSrc\GrokSdkPhp;

final class Env
{
    /** `XAI_API_KEY` is checked first, then `GROK_API_KEY`. An empty value counts as unset. */
    public static function apiKey(): ?string
    {
        foreach (['XAI_API_KEY', 'GROK_API_KEY'] as $name) {
            $key = getenv($name);
            if (! is_string($key) || $key === '') {
                $key = $_ENV[$name] ?? $_SERVER[$name] ?? null;
            }
            if (is_string($key) && $key !== '') {
                return $key;
            }
        }

        return null;
    }

    public static function debugEnabled(): bool
    {
        return getenv('XAI_DEBUG') === '1' || (($_ENV['XAI_DEBUG'] ?? null) === '1');
    }

    public static function language(): string
    {
        return 'php/' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
    }
}
