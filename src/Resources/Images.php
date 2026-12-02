<?php

declare(strict_types=1);

namespace TiborSrc\GrokSdkPhp\Resources;

use TiborSrc\GrokSdkPhp\APIProtocolError;
use TiborSrc\GrokSdkPhp\Http\AbortSignal;
use TiborSrc\GrokSdkPhp\Porcelain;
use TiborSrc\GrokSdkPhp\Record;
use TiborSrc\GrokSdkPhp\Grok;
use TiborSrc\GrokSdkPhp\Transport;
use TiborSrc\GrokSdkPhp\Usage;

use function TiborSrc\GrokSdkPhp\requestIds;

final class Images
{
    public function __construct(private readonly Grok $client) {}

    /** @param array<string, mixed> $body
     * @param array<string, mixed> $opts
     */
    public function generate(array $body, array $opts = []): Record
    {
        $result = Transport::send($this->client, [
            'method' => 'POST',
            'path' => '/images/generations',
            'body' => $body,
            'opts' => $opts,
        ]);

        return self::toImageResponse($result->payload, $result->http);
    }

    /** @param array<string, mixed> $body
     * @param array<string, mixed> $opts
     */
    public function edit(array $body, array $opts = []): Record
    {
        $signal = $opts['signal'] ?? null;
        $payload = Porcelain::inlineImageInputs($body, $signal instanceof AbortSignal ? $signal : null);
        $result = Transport::send($this->client, [
            'method' => 'POST',
            'path' => '/images/edits',
            'body' => $payload,
            'opts' => $opts,
        ]);

        return self::toImageResponse($result->payload, $result->http);
    }

    private static function toImageResponse(mixed $payload, \TiborSrc\GrokSdkPhp\HttpMeta $http): Record
    {
        $body = Wire::requireRecord($payload, $http, 'Image response');
        if (! is_array($body['data'] ?? null) || ! array_is_list($body['data'])) {
            throw new APIProtocolError('Image response is missing data', [
                ...requestIds($http),
                'body' => $body,
            ]);
        }
        $body['usage'] = Usage::mapMedia($body['usage'] ?? null);
        $body['http'] = $http;

        return new Record($body);
    }
}
