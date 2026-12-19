<?php

declare(strict_types=1);

namespace TiborSrc\GrokSdkPhp\Resources;

use TiborSrc\GrokSdkPhp\APIProtocolError;
use TiborSrc\GrokSdkPhp\BinaryResponse;
use TiborSrc\GrokSdkPhp\Http\AbortSignal;
use TiborSrc\GrokSdkPhp\Http\Blob;
use TiborSrc\GrokSdkPhp\Http\File;
use TiborSrc\GrokSdkPhp\Http\FormData;
use TiborSrc\GrokSdkPhp\Page;
use TiborSrc\GrokSdkPhp\Porcelain;
use TiborSrc\GrokSdkPhp\Realtime;
use TiborSrc\GrokSdkPhp\RealtimeConnection;
use TiborSrc\GrokSdkPhp\Record;
use TiborSrc\GrokSdkPhp\Grok;
use TiborSrc\GrokSdkPhp\Transport;

use function TiborSrc\GrokSdkPhp\requestIds;

final class VoiceResource
{
    /** @var list<string> */
    private const AUDIO_FORMATS = [
        'pcm', 'mulaw', 'alaw', 'wav', 'mp3', 'ogg', 'opus', 'flac', 'aac', 'mp4', 'm4a', 'mkv', 'webm', 'avi', 'mov',
    ];

    /** MIME subtypes, without an `x-` prefix, whose format has another name. */
    private const SUBTYPE_FORMATS = [
        'mpeg' => 'mp3',
        'wave' => 'wav',
        'matroska' => 'mkv',
        'msvideo' => 'avi',
        'vnd.avi' => 'avi',
        'quicktime' => 'mov',
    ];

    public readonly CustomVoices $custom;

    public readonly ClientSecrets $clientSecrets;

    public readonly RealtimeVoice $realtime;

    public readonly RealtimeCalls $calls;

    public function __construct(private readonly Grok $client)
    {
        $this->custom = new CustomVoices($client);
        $this->clientSecrets = new ClientSecrets($client);
        $this->realtime = new RealtimeVoice($client);
        $this->calls = new RealtimeCalls($client);
    }

    /** @param array<string, mixed> $body
     * @param array<string, mixed> $opts
     */
    public function speak(array $body, array $opts = []): BinaryResponse|Record
    {
        $binary = ($body['with_timestamps'] ?? null) !== true;
        $result = Transport::send($this->client, [
            'method' => 'POST',
            'path' => '/tts',
            'body' => $body,
            'binary' => $binary,
            'opts' => $opts,
        ]);
        if ($binary) {
            return new BinaryResponse($result->body, $result->http);
        }
        $speech = Wire::requireRecord($result->payload, $result->http, 'Speech response');
        if (! is_string($speech['audio'] ?? null)) {
            throw new APIProtocolError('Speech response is missing audio', [
                ...requestIds($result->http),
                'body' => $speech,
            ]);
        }

        return Wire::withHttp($speech, $result->http);
    }

    /**
     * `redact` is a list of groups (`pii`, `pci`, `phi`) or single types such as `ssn`, each sent as
     * its own `redact` field. The API replaces matching values in `text`, `words`, and `channels`
     * with tags such as `[NAME_1]`. With `show_redacted_text` set to true, each redacted word has
     * the original words in `redacted_text`. The streaming endpoint at `wss://api.grok.com/v1/stt`
     * takes the same `redact` query parameters and sends no interim results while it is set.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $opts
     */
    public function transcribe(array $body, array $opts = []): Record
    {
        $signal = $opts['signal'] ?? null;
        $result = Transport::send($this->client, [
            'method' => 'POST',
            'path' => '/stt',
            'body' => self::toFormData($body, $signal instanceof AbortSignal ? $signal : null),
            'opts' => $opts,
        ]);
        $transcription = Wire::requireRecord($result->payload, $result->http, 'Transcription');
        if (! is_string($transcription['text'] ?? null)) {
            throw new APIProtocolError('Transcription is missing text', [
                ...requestIds($result->http),
                'body' => $transcription,
            ]);
        }

        return Wire::withHttp($transcription, $result->http);
    }

    /** @param array<string, mixed> $opts */
    public function list(array $opts = []): Record
    {
        $result = Transport::send($this->client, [
            'method' => 'GET',
            'path' => '/tts/voices',
            'opts' => $opts,
        ]);
        $body = Wire::requireRecord($result->payload, $result->http, 'Voice list');
        if (! is_array($body['voices'] ?? null) || ! array_is_list($body['voices'])) {
            throw new APIProtocolError('Voice list is missing voices', [
                ...requestIds($result->http),
                'body' => $body,
            ]);
        }

        return Wire::withHttp($body, $result->http);
    }

    /** @param array<string, mixed> $opts */
    public function get(string $voiceId, array $opts = []): Record
    {
        $result = Transport::send($this->client, [
            'method' => 'GET',
            'path' => '/tts/voices/' . Wire::encodePath($voiceId),
            'opts' => $opts,
        ]);
        $body = Wire::requireRecord($result->payload, $result->http, 'Voice');
        if (! is_string($body['voice_id'] ?? null)) {
            throw new APIProtocolError('Voice response is missing voice_id', [
                ...requestIds($result->http),
                'body' => $body,
            ]);
        }

        return Wire::withHttp($body, $result->http);
    }

    /** @param array<string, mixed> $body */
    public static function toFormData(array $body, ?AbortSignal $signal = null): FormData
    {
        $form = new FormData();
        $file = $body['file'] ?? null;
        foreach ($body as $name => $value) {
            if ($name === 'file') {
                continue;
            }
            $items = is_array($value) && array_is_list($value) ? $value : [$value];
            foreach ($items as $item) {
                $form->append((string) $name, self::jsString($item));
            }
        }
        if ($file instanceof Blob) {
            $filename = self::audioFileName($file, array_key_exists('audio_format', $body), $signal);
            if ($filename === null) {
                $form->append('file', $file);
            } else {
                $form->append('file', $file, $filename);
            }
        }

        return $form;
    }

    /**
     * The API can read the audio format from the file name, which FormData sets to `blob` for a Blob
     * without one. For such a Blob, returns a name such as `audio.mp3` from its MIME type, or from its
     * first bytes if it has none, unless `audio_format` is set.
     */
    private static function audioFileName(Blob $file, bool $audioFormatSet, ?AbortSignal $signal): ?string
    {
        if ($audioFormatSet || ($file instanceof File && $file->name !== '')) {
            return null;
        }
        $essence = strtolower(trim(explode(';', $file->type, 2)[0]));
        if ($essence === '' || $essence === 'application/octet-stream') {
            $sniffed = Porcelain::readAudioFormat($file, $signal);

            return $sniffed === null ? null : 'audio.' . $sniffed;
        }
        $subtype = explode('/', $essence, 2)[1] ?? '';
        $subtype = preg_replace('/^x-/', '', $subtype) ?? $subtype;
        $format = self::SUBTYPE_FORMATS[$subtype] ?? $subtype;

        return in_array($format, self::AUDIO_FORMATS, true) ? 'audio.' . $format : null;
    }

    public static function jsString(mixed $value): string
    {
        if ($value === true) {
            return 'true';
        }
        if ($value === false) {
            return 'false';
        }
        if ($value === null) {
            return 'null';
        }
        if (is_array($value)) {
            return '[object Object]';
        }

        return (string) $value;
    }
}

final class CustomVoices
{
    public function __construct(private readonly Grok $client) {}

    /** @param array<string, mixed> $body
     * @param array<string, mixed> $opts
     */
    public function create(array $body, array $opts = []): Record
    {
        $signal = $opts['signal'] ?? null;
        $result = Transport::send($this->client, [
            'method' => 'POST',
            'path' => '/custom-voices',
            'body' => VoiceResource::toFormData($body, $signal instanceof AbortSignal ? $signal : null),
            'opts' => $opts,
        ]);

        return self::toVoice($result->payload, $result->http);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $opts
     */
    public function list(array $query = [], array $opts = []): Page
    {
        $client = $this->client;

        return Page::tokens(
            $query,
            static function (array $pageQuery) use ($client, $opts): array {
                $result = Transport::send($client, [
                    'method' => 'GET',
                    'path' => '/custom-voices',
                    'query' => $pageQuery,
                    'opts' => $opts,
                ]);
                $body = Wire::requireRecord($result->payload, $result->http, 'Custom voice list');
                if (! is_array($body['voices'] ?? null) || ! array_is_list($body['voices'])) {
                    throw new APIProtocolError('Custom voice list is missing voices', [
                        ...requestIds($result->http),
                        'body' => $body,
                    ]);
                }
                $body['http'] = $result->http;

                return $body;
            },
            static fn (array $page): array => $page['voices'],
        );
    }

    /** @param array<string, mixed> $opts */
    public function get(string $voiceId, array $opts = []): Record
    {
        $result = Transport::send($this->client, [
            'method' => 'GET',
            'path' => '/custom-voices/' . Wire::encodePath($voiceId),
            'opts' => $opts,
        ]);

        return self::toVoice($result->payload, $result->http);
    }

    /** @param array<string, mixed> $body
     * @param array<string, mixed> $opts
     */
    public function update(string $voiceId, array $body, array $opts = []): Record
    {
        $result = Transport::send($this->client, [
            'method' => 'PATCH',
            'path' => '/custom-voices/' . Wire::encodePath($voiceId),
            'body' => $body,
            'opts' => $opts,
        ]);

        return self::toVoice($result->payload, $result->http);
    }

    /** @param array<string, mixed> $opts */
    public function delete(string $voiceId, array $opts = []): Record
    {
        $result = Transport::send($this->client, [
            'method' => 'DELETE',
            'path' => '/custom-voices/' . Wire::encodePath($voiceId),
            'opts' => $opts,
        ]);
        $body = Wire::requireRecord($result->payload, $result->http, 'Custom voice delete response');
        if (($body['deleted'] ?? null) !== true) {
            throw new APIProtocolError('Custom voice delete response is missing deleted=true', [
                ...requestIds($result->http),
                'body' => $body,
            ]);
        }

        return Wire::withHttp($body, $result->http);
    }

    /** @param array<string, mixed> $opts */
    public function getAudio(string $voiceId, array $opts = []): BinaryResponse
    {
        $result = Transport::send($this->client, [
            'method' => 'GET',
            'path' => '/custom-voices/' . Wire::encodePath($voiceId) . '/audio',
            'binary' => true,
            'opts' => $opts,
        ]);

        return new BinaryResponse($result->body, $result->http);
    }

    private static function toVoice(mixed $payload, \TiborSrc\GrokSdkPhp\HttpMeta $http): Record
    {
        $body = Wire::requireRecord($payload, $http, 'Custom voice');
        if (! is_string($body['voice_id'] ?? null)) {
            throw new APIProtocolError('Custom voice response is missing voice_id', [
                ...requestIds($http),
                'body' => $body,
            ]);
        }

        return Wire::withHttp($body, $http);
    }
}

final class ClientSecrets
{
    public function __construct(private readonly Grok $client) {}

    /** @param array<string, mixed> $body
     * @param array<string, mixed> $opts
     */
    public function create(array $body = [], array $opts = []): Record
    {
        $result = Transport::send($this->client, [
            'method' => 'POST',
            'path' => '/realtime/client_secrets',
            'body' => $body,
            'opts' => $opts,
        ]);
        $secret = Wire::requireRecord($result->payload, $result->http, 'Client secret');
        if (! is_string($secret['value'] ?? null)) {
            throw new APIProtocolError('Client secret response is missing value', [
                ...requestIds($result->http),
                'body' => $secret,
            ]);
        }

        return Wire::withHttp($secret, $result->http);
    }
}

final class RealtimeVoice
{
    public function __construct(private readonly Grok $client) {}

    /**
     * Open a server-side WebSocket connection to the Grok Realtime Speech to Speech API.
     *
     * Authenticates with the client's API key via the `Authorization: Bearer` upgrade header.
     * For browser clients, mint an ephemeral token with `$client->voice->clientSecrets->create()`
     * on your server and call `connectRealtime(['clientSecret' => $secret])`.
     *
     * @param array<string, mixed> $options
     */
    public function connect(array $options = []): RealtimeConnection
    {
        return Realtime::connectServer($this->client, $options);
    }
}

final class RealtimeCalls
{
    public function __construct(private readonly Grok $client) {}

    /**
     * End an active SIP call.
     *
     * @param array<string, mixed> $opts
     */
    public function hangup(string $callId, array $opts = []): Record
    {
        $result = Transport::send($this->client, [
            'method' => 'POST',
            'path' => '/realtime/calls/' . Wire::encodePath($callId) . '/hangup',
            'opts' => $opts,
        ]);

        return new Record(['http' => $result->http]);
    }

    /**
     * Transfer an active SIP call to a PSTN (`tel:+E.164`) or SIP (`sip:user@host`) destination.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $opts
     */
    public function refer(string $callId, array $body, array $opts = []): Record
    {
        $result = Transport::send($this->client, [
            'method' => 'POST',
            'path' => '/realtime/calls/' . Wire::encodePath($callId) . '/refer',
            'body' => $body,
            'opts' => $opts,
        ]);

        return new Record(['http' => $result->http]);
    }
}
