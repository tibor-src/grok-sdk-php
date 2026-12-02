<?php

declare(strict_types=1);

namespace TiborSrc\GrokSdkPhp\Http;

class Blob
{
    public function __construct(
        public readonly string $bytes,
        public readonly string $type = '',
    ) {}
}
