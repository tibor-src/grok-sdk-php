<?php

declare(strict_types=1);

namespace TiborSrc\GrokSdkPhp;

use TiborSrc\GrokSdkPhp\Http\AbortSignal;
use TiborSrc\GrokSdkPhp\Http\Blob;
use TiborSrc\GrokSdkPhp\Http\HeaderBag;

final class Realtime
{
    public const DEFAULT_CONNECT_TIMEOUT_MS = 30_000;

    public const DEFAULT_MAX_EVENT_BUFFER_SIZE = 1_000;

    public const CLIENT_SECRET_PROTOCOL_PREFIX = 'xai-client-secret.';

    public const WS_PROTOCOL_TOKEN_RE = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/';

    public const DEFAULT_CONNECT_ERROR_MESSAGE = 'Realtime WebSocket connection failed before opening; check your API key or client secret, model, and network access';

    public const DEFAULT_TRANSPORT_ERROR_MESSAGE = 'WebSocket connection error';

    /**
     * @param array{model?: string, call_id?: string, conversation_id?: string, reasoning?: array{effort?: mixed}} $query
     */
    public static function buildUrl(string $baseURL, array $query = []): string
    {
        $url = Transport::joinUrl($baseURL, '/realtime');
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'])) {
            throw new \TypeError('Unsupported realtime URL protocol: ');
        }
        $scheme = strtolower((string) $parts['scheme']);
        if ($scheme === 'https') {
            $scheme = 'wss';
        } elseif ($scheme === 'http') {
            $scheme = 'ws';
        } elseif ($scheme !== 'wss' && $scheme !== 'ws') {
            throw new \TypeError('Unsupported realtime URL protocol: ' . $parts['scheme'] . ':');
        }
        $host = $parts['host'] ?? '';
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $path = $parts['path'] ?? '';
        $out = $scheme . '://' . $host . $port . $path;
        $params = [];
        if (isset($query['model'])) {
            $params['model'] = (string) $query['model'];
        }
        if (isset($query['call_id'])) {
            $params['call_id'] = (string) $query['call_id'];
        }
        if (isset($query['conversation_id'])) {
            $params['conversation_id'] = (string) $query['conversation_id'];
        }
        if (isset($query['reasoning']['effort'])) {
            $params['reasoning.effort'] = (string) $query['reasoning']['effort'];
        }

        return Transport::withQuery($out, $params);
    }

    /**
     * Server-side realtime connection. Authenticates with the client's API key via
     * `Authorization: Bearer` on the WebSocket upgrade.
     *
     * @param array<string, mixed> $options
     */
    public static function connectServer(Grok $client, array $options = []): RealtimeConnection
    {
        $impl = self::resolveWebSocket($options['WebSocket'] ?? null);
        $url = self::buildUrl($client->baseURL, [
            'model' => $options['model'] ?? null,
            'call_id' => $options['call_id'] ?? null,
            'conversation_id' => $options['conversation_id'] ?? null,
            'reasoning' => is_array($options['reasoning'] ?? null) ? $options['reasoning'] : null,
        ]);
        $built = self::buildServerHeaders($client, is_array($options['headers'] ?? null) ? $options['headers'] : null);

        return self::openWebSocket([
            'url' => $url,
            'WebSocket' => $impl,
            'headers' => $built['headers'],
            'signal' => $options['signal'] ?? null,
            'timeout' => $options['timeout'] ?? null,
            'maxEventBufferSize' => $options['maxEventBufferSize'] ?? null,
            'clientRequestId' => $built['clientRequestId'],
        ]);
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function connect(array $options): RealtimeConnection
    {
        if (array_key_exists('apiKey', $options)) {
            throw new \RuntimeException(
                'Grok: connectRealtime() authenticates with a clientSecret; use client->voice->realtime->connect() to authenticate with an API key',
            );
        }
        $rawSecret = $options['clientSecret'] ?? null;
        if (is_array($rawSecret) && is_string($rawSecret['value'] ?? null)) {
            $rawSecret = $rawSecret['value'];
        } elseif (is_object($rawSecret) && isset($rawSecret->value) && is_string($rawSecret->value)) {
            $rawSecret = $rawSecret->value;
        }
        if (! is_string($rawSecret)) {
            throw new \TypeError('Grok: clientSecret must be a non-empty string or a ClientSecret object');
        }
        $secret = trim($rawSecret);
        if ($secret === '') {
            throw new \TypeError('Grok: clientSecret must be a non-empty string or a ClientSecret object');
        }
        if (preg_match(self::WS_PROTOCOL_TOKEN_RE, $secret) !== 1) {
            throw new \TypeError('Grok: clientSecret contains characters that are not valid in a WebSocket subprotocol');
        }
        $impl = self::resolveWebSocket($options['WebSocket'] ?? null);
        $baseURL = rtrim(is_string($options['baseURL'] ?? null) ? $options['baseURL'] : Transport::DEFAULT_BASE_URL, '/');
        $url = self::buildUrl($baseURL, [
            'model' => $options['model'] ?? null,
            'conversation_id' => $options['conversation_id'] ?? null,
            'reasoning' => is_array($options['reasoning'] ?? null) ? $options['reasoning'] : null,
        ]);

        return self::openWebSocket([
            'url' => $url,
            'WebSocket' => $impl,
            'protocols' => [self::CLIENT_SECRET_PROTOCOL_PREFIX . $secret],
            'signal' => $options['signal'] ?? null,
            'timeout' => $options['timeout'] ?? null,
            'maxEventBufferSize' => $options['maxEventBufferSize'] ?? null,
            'clientRequestId' => null,
        ]);
    }

    /** @param mixed $custom */
    public static function resolveWebSocket(mixed $custom): mixed
    {
        if ($custom !== null) {
            return $custom;
        }

        return StreamRealtimeWebSocket::class;
    }

    /**
     * @param array<string, mixed>|null $extraHeaders
     * @return array{headers: array<string, string>, clientRequestId: string}
     */
    public static function buildServerHeaders(Grok $client, ?array $extraHeaders): array
    {
        $headers = HeaderBag::from($client->defaultHeaders);
        if ($extraHeaders !== null) {
            foreach (HeaderBag::from($extraHeaders)->entries() as [$name, $value]) {
                $headers->set($name, $value);
            }
        }
        $clientRequestId = $headers->get(Transport::CLIENT_REQUEST_ID_HEADER) ?? Transport::uuid();
        if (! $headers->has('authorization')) {
            $headers->set('authorization', 'Bearer ' . Credentials::get($client));
        }
        if (! $headers->has('user-agent')) {
            $headers->set('user-agent', SDK_USER_AGENT);
        }
        $headers->set(Transport::CLIENT_REQUEST_ID_HEADER, $clientRequestId);
        $headers->set('xai-sdk-version', 'php/' . SDK_VERSION);
        $headers->set('xai-sdk-language', Env::language());
        $out = [];
        foreach ($headers->entries() as [$name, $value]) {
            $out[strtolower($name)] = $value;
        }

        return ['headers' => $out, 'clientRequestId' => $clientRequestId];
    }

    /**
     * @param array{
     *   url: string,
     *   WebSocket: mixed,
     *   protocols?: list<string>,
     *   headers?: array<string, string>,
     *   signal?: mixed,
     *   timeout?: mixed,
     *   maxEventBufferSize?: mixed,
     *   clientRequestId: ?string
     * } $init
     */
    public static function openWebSocket(array $init): RealtimeConnection
    {
        $url = $init['url'];
        $impl = $init['WebSocket'];
        $protocols = $init['protocols'] ?? null;
        $headers = $init['headers'] ?? null;
        $signal = $init['signal'] ?? null;
        if (! $signal instanceof AbortSignal) {
            $signal = null;
        }
        $timeout = $init['timeout'] ?? self::DEFAULT_CONNECT_TIMEOUT_MS;
        $timeout = is_numeric($timeout) ? (int) $timeout : self::DEFAULT_CONNECT_TIMEOUT_MS;
        $clientRequestId = $init['clientRequestId'];

        if ($signal instanceof AbortSignal && $signal->aborted) {
            throw self::attachClientRequestId(errorFromAbort($signal, null), $clientRequestId);
        }

        try {
            $ws = self::constructWebSocket($impl, $url, $protocols, $headers, $timeout);
        } catch (\Throwable $err) {
            throw self::attachClientRequestId(errorFromUnknown($err, null), $clientRequestId);
        }

        $onError = null;
        $onClose = null;
        $connectError = null;
        $connectClosed = null;

        $onError = static function (mixed $event) use (&$connectError): void {
            $connectError ??= $event;
        };
        $onClose = static function (mixed $event) use (&$connectClosed): void {
            $connectClosed ??= $event;
        };

        $ws->addEventListener('error', $onError);
        $ws->addEventListener('close', $onClose);
        if (is_object($ws) && is_callable([$ws, 'flushConnect'])) {
            $ws->flushConnect();
        }

        if ($ws->readyState() >= RealtimeWebSocket::CLOSING) {
            $ws->removeEventListener('error', $onError);
            $ws->removeEventListener('close', $onClose);
            $info = self::closeInfoFromEvent($connectClosed ?? []);
            $detail = $info['reason'] !== '' ? ': ' . $info['reason'] : '';
            throw new APIConnectionError(
                'WebSocket closed before opening (code ' . $info['code'] . $detail . ')',
                ['clientRequestId' => $clientRequestId],
            );
        }

        if ($ws->readyState() !== RealtimeWebSocket::OPEN) {
            $deadline = microtime(true) + (Transport::limitMs($timeout) / 1000);
            while ($ws->readyState() === RealtimeWebSocket::CONNECTING && $connectError === null && $connectClosed === null) {
                if ($signal instanceof AbortSignal && $signal->isAborted()) {
                    $ws->removeEventListener('error', $onError);
                    $ws->removeEventListener('close', $onClose);
                    self::safeClose($ws);
                    throw self::attachClientRequestId(errorFromAbort($signal, null), $clientRequestId);
                }
                if (microtime(true) >= $deadline) {
                    $ws->removeEventListener('error', $onError);
                    $ws->removeEventListener('close', $onClose);
                    self::safeClose($ws);
                    throw new TimeoutError('WebSocket connection timed out', ['clientRequestId' => $clientRequestId]);
                }
                if (is_object($ws) && is_callable([$ws, 'flushConnect'])) {
                    $ws->flushConnect();
                    if ($ws->readyState() !== RealtimeWebSocket::CONNECTING || $connectError !== null || $connectClosed !== null) {
                        break;
                    }
                }
                usleep(5_000);
            }
        }

        $ws->removeEventListener('error', $onError);
        $ws->removeEventListener('close', $onClose);

        if ($connectError !== null) {
            self::safeClose($ws);
            throw self::connectionErrorFromEvent($connectError, $clientRequestId, self::DEFAULT_CONNECT_ERROR_MESSAGE);
        }
        if ($connectClosed !== null || $ws->readyState() >= RealtimeWebSocket::CLOSING) {
            $info = self::closeInfoFromEvent($connectClosed ?? []);
            $detail = $info['reason'] !== '' ? ': ' . $info['reason'] : '';
            throw new APIConnectionError(
                'WebSocket closed before opening (code ' . $info['code'] . $detail . ')',
                ['clientRequestId' => $clientRequestId],
            );
        }

        return new RealtimeConnection($ws, [
            'url' => $url,
            'maxEventBufferSize' => $init['maxEventBufferSize'] ?? null,
            'clientRequestId' => $clientRequestId,
        ]);
    }

    /** @param list<string>|null $protocols
     * @param array<string, string>|null $headers
     */
    private static function constructWebSocket(mixed $impl, string $url, ?array $protocols, ?array $headers, int $timeout): RealtimeWebSocket
    {
        if (is_object($impl) && $impl instanceof RealtimeWebSocket) {
            return $impl;
        }
        $class = is_string($impl) ? $impl : null;
        if ($class === null || ! class_exists($class)) {
            throw new APIConnectionError(
                'Grok: WebSocket is unavailable; pass a WebSocket constructor option',
            );
        }
        if (is_a($class, StreamRealtimeWebSocket::class, true)) {
            return new $class($url, [
                'headers' => $headers ?? [],
                'protocols' => $protocols ?? [],
                'timeout' => $timeout,
            ]);
        }
        if ($protocols !== null) {
            return new $class($url, $protocols);
        }

        return new $class($url, ['headers' => $headers ?? []]);
    }

    public static function safeClose(RealtimeWebSocket $ws): void
    {
        if ($ws->readyState() === RealtimeWebSocket::CLOSED) {
            return;
        }
        $noop = static function (): void {};
        $detach = static function () use ($ws, $noop, &$detach): void {
            try {
                $ws->removeEventListener('error', $noop);
            } catch (\Throwable) {
            }
            try {
                $ws->removeEventListener('close', $detach);
            } catch (\Throwable) {
            }
        };
        try {
            $ws->addEventListener('error', $noop);
            $ws->addEventListener('close', $detach);
        } catch (\Throwable) {
        }
        try {
            if ($ws->readyState() === RealtimeWebSocket::CONNECTING || $ws->readyState() === RealtimeWebSocket::OPEN) {
                $ws->close();
            }
        } catch (\Throwable) {
            $detach();
        }
    }

    public static function connectionErrorFromEvent(mixed $event, ?string $clientRequestId, string $fallbackMessage): APIError
    {
        if (is_record($event)) {
            if (($event['error'] ?? null) instanceof APIError) {
                return $event['error'];
            }
            $cause = $event['error'] ?? $event;
            $errorMessage = is_record($event['error'] ?? null) ? self::nonEmptyMessage($event['error']['message'] ?? null) : null;
            if ($errorMessage === null && ($event['error'] ?? null) instanceof \Throwable) {
                $errorMessage = self::nonEmptyMessage($event['error']->getMessage());
            }
            $message = $errorMessage ?? self::nonEmptyMessage($event['message'] ?? null) ?? $fallbackMessage;

            return new APIConnectionError($message, ['clientRequestId' => $clientRequestId, 'cause' => $cause]);
        }
        if ($event instanceof \Throwable) {
            $message = self::nonEmptyMessage($event->getMessage()) ?? $fallbackMessage;

            return new APIConnectionError($message, ['clientRequestId' => $clientRequestId, 'cause' => $event]);
        }

        return new APIConnectionError($fallbackMessage, ['clientRequestId' => $clientRequestId, 'cause' => $event]);
    }

    /** @return array{code: int, reason: string, wasClean: bool} */
    public static function closeInfoFromEvent(mixed $event): array
    {
        if (is_record($event)) {
            return [
                'code' => is_int($event['code'] ?? null) ? $event['code'] : 1005,
                'reason' => is_string($event['reason'] ?? null) ? $event['reason'] : '',
                'wasClean' => is_bool($event['wasClean'] ?? null) ? $event['wasClean'] : false,
            ];
        }

        return ['code' => 1005, 'reason' => '', 'wasClean' => false];
    }

    public static function nonEmptyMessage(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    public static function attachClientRequestId(mixed $err, ?string $clientRequestId): mixed
    {
        return $clientRequestId !== null ? withClientRequestId($err, $clientRequestId) : $err;
    }
}

/**
 * Active WebSocket connection to the Grok Realtime Speech to Speech API.
 *
 * Consume typed server events through `on()` listeners or by iterating the connection with
 * `foreach ($connection as $event)`. Binary audio frames (when `audio.output.transport` is
 * `"binary"`) are delivered to `onAudio()` listeners rather than the JSON event stream.
 *
 * @implements \IteratorAggregate<int, array<string, mixed>>
 */
final class RealtimeConnection implements \IteratorAggregate
{
    public readonly string $url;

    private RealtimeWebSocket $ws;

    private ?string $clientRequestId;

    private int $maxEventBufferSize;

    /** @var array<string, list<callable(array<string, mixed>): void>> */
    private array $eventListeners = [];

    /** @var list<callable(array<string, mixed>): void> */
    private array $wildcardListeners = [];

    /** @var list<callable(string): void> */
    private array $audioListeners = [];

    /** @var list<callable(APIError): void> */
    private array $errorListeners = [];

    private bool $isClosed = false;

    /** @var array{code: int, reason: string, wasClean: bool}|null */
    private ?array $closeInfo = null;

    /** @var list<array{kind: 'event', event: array<string, mixed>}|array{kind: 'error', error: APIError}> */
    private array $queue = [];

    private int $eventCount = 0;

    private bool $iterating = false;

    /** @var callable(mixed): void */
    private $onMessageBound;

    /** @var callable(mixed): void */
    private $onErrorBound;

    /** @var callable(mixed): void */
    private $onCloseBound;

    /**
     * @param array{url: string, maxEventBufferSize?: mixed, clientRequestId?: string|null} $init
     */
    public function __construct(RealtimeWebSocket $ws, array $init)
    {
        $this->ws = $ws;
        $this->url = $init['url'];
        $this->clientRequestId = $init['clientRequestId'] ?? null;
        $rawLimit = $init['maxEventBufferSize'] ?? null;
        $this->maxEventBufferSize = is_numeric($rawLimit) && is_finite((float) $rawLimit)
            ? max(0, (int) $rawLimit)
            : Realtime::DEFAULT_MAX_EVENT_BUFFER_SIZE;

        $this->onMessageBound = function (mixed $event): void {
            $this->handleMessage($event);
        };
        $this->onErrorBound = function (mixed $event): void {
            $this->handleSocketError($event);
        };
        $this->onCloseBound = function (mixed $event): void {
            $this->handleClose($event);
        };

        if ($ws->readyState() === RealtimeWebSocket::CLOSED) {
            $this->isClosed = true;
            $this->closeInfo = ['code' => 1005, 'reason' => '', 'wasClean' => false];

            return;
        }

        try {
            $ws->binaryType = 'arraybuffer';
        } catch (\Throwable) {
        }

        $ws->addEventListener('message', $this->onMessageBound);
        $ws->addEventListener('error', $this->onErrorBound);
        $ws->addEventListener('close', $this->onCloseBound);
    }

    public function readyState(): int
    {
        return $this->ws->readyState();
    }

    public function isOpen(): bool
    {
        return ! $this->isClosed && $this->ws->readyState() === RealtimeWebSocket::OPEN;
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'readyState' => $this->readyState(),
            'isOpen' => $this->isOpen(),
            default => null,
        };
    }

    public function __isset(string $name): bool
    {
        return $name === 'readyState' || $name === 'isOpen';
    }

    /** @param array<string, mixed> $event */
    public function send(array $event): void
    {
        if (! $this->isOpen()) {
            throw new APIConnectionError('Cannot send event: WebSocket is not open', [
                'clientRequestId' => $this->clientRequestId,
            ]);
        }
        $this->ws->send(Json::encode($event));
    }

    public function sendAudio(string $data): void
    {
        if (! $this->isOpen()) {
            throw new APIConnectionError('Cannot send audio: WebSocket is not open', [
                'clientRequestId' => $this->clientRequestId,
            ]);
        }
        if ($this->ws instanceof StreamRealtimeWebSocket) {
            $this->ws->sendBinary($data);

            return;
        }
        $this->ws->send($data);
    }

    /**
     * Subscribe to a server event type, or `"*"` for every event. Returns an unsubscribe function.
     *
     * @param callable(array<string, mixed>): void $handler
     * @return \Closure(): void
     */
    public function on(string $type, callable $handler): \Closure
    {
        if ($this->isClosed) {
            return static function (): void {};
        }
        if ($type === '*') {
            $this->wildcardListeners[] = $handler;

            return function () use ($handler): void {
                $this->wildcardListeners = array_values(array_filter(
                    $this->wildcardListeners,
                    static fn (callable $existing): bool => $existing !== $handler,
                ));
            };
        }
        $this->eventListeners[$type][] = $handler;

        return function () use ($type, $handler): void {
            if (! isset($this->eventListeners[$type])) {
                return;
            }
            $this->eventListeners[$type] = array_values(array_filter(
                $this->eventListeners[$type],
                static fn (callable $existing): bool => $existing !== $handler,
            ));
            if ($this->eventListeners[$type] === []) {
                unset($this->eventListeners[$type]);
            }
        };
    }

    /**
     * @param callable(string): void $handler
     * @return \Closure(): void
     */
    public function onAudio(callable $handler): \Closure
    {
        if ($this->isClosed) {
            return static function (): void {};
        }
        $this->audioListeners[] = $handler;

        return function () use ($handler): void {
            $this->audioListeners = array_values(array_filter(
                $this->audioListeners,
                static fn (callable $existing): bool => $existing !== $handler,
            ));
        };
    }

    /**
     * Subscribe to client-side protocol errors and post-open WebSocket transport errors.
     * Server `"error"` events are delivered through `on('error', ...)`.
     *
     * @param callable(APIError): void $handler
     * @return \Closure(): void
     */
    public function onError(callable $handler): \Closure
    {
        if ($this->isClosed) {
            return static function (): void {};
        }
        $this->errorListeners[] = $handler;

        return function () use ($handler): void {
            $this->errorListeners = array_values(array_filter(
                $this->errorListeners,
                static fn (callable $existing): bool => $existing !== $handler,
            ));
        };
    }

    public function close(?int $code = null, ?string $reason = null): void
    {
        if ($this->isClosed) {
            return;
        }
        if ($this->ws->readyState() === RealtimeWebSocket::CONNECTING || $this->ws->readyState() === RealtimeWebSocket::OPEN) {
            $this->ws->close($code, $reason);
        }
    }

    /**
     * Wait until the WebSocket closes, then return `{code, reason, wasClean}`.
     *
     * @return array{code: int, reason: string, wasClean: bool}
     */
    public function waitClosed(): array
    {
        while ($this->closeInfo === null) {
            if (! $this->canReceive()) {
                break;
            }
            $this->pump();
        }
        if ($this->closeInfo === null) {
            $this->closeInfo = ['code' => 1005, 'reason' => '', 'wasClean' => false];
        }

        return $this->closeInfo;
    }

    /** @return \Traversable<int, array<string, mixed>> */
    public function getIterator(): \Traversable
    {
        if ($this->iterating) {
            throw new \RuntimeException('RealtimeConnection is already being iterated');
        }
        $this->iterating = true;

        return (function () {
            try {
                while (true) {
                    if ($this->queue !== []) {
                        $item = array_shift($this->queue);
                        if ($item['kind'] === 'error') {
                            throw $item['error'];
                        }
                        $this->eventCount--;
                        yield $item['event'];

                        continue;
                    }
                    if ($this->isClosed) {
                        return;
                    }
                    $this->pump();
                    if ($this->queue === [] && ! $this->isClosed && ! $this->canReceive()) {
                        return;
                    }
                }
            } finally {
                $this->iterating = false;
            }
        })();
    }

    public function pump(): void
    {
        if ($this->isClosed) {
            return;
        }
        if ($this->canReceive()) {
            $this->ws->receive();
        }
    }

    private function canReceive(): bool
    {
        return is_object($this->ws) && is_callable([$this->ws, 'receive']);
    }

    private function handleMessage(mixed $rawEvent): void
    {
        $data = is_record($rawEvent) && array_key_exists('data', $rawEvent) ? $rawEvent['data'] : $rawEvent;
        $binary = is_record($rawEvent) && ($rawEvent['binary'] ?? false) === true;
        if (is_string($data) && ! $binary) {
            if ($this->looksLikeJsonObject($data) || $this->looksLikeJsonText($data)) {
                $this->handleTextFrame($data);

                return;
            }
            $this->emitAudio($data);

            return;
        }
        if (is_string($data) && $binary) {
            $this->emitAudio($data);

            return;
        }
        if ($data instanceof Blob) {
            $this->emitAudio($data->bytes);

            return;
        }
        $this->emitProtocolError(new APIProtocolError('Unexpected WebSocket message payload', [
            'clientRequestId' => $this->clientRequestId,
            'body' => $data,
        ]));
    }

    private function looksLikeJsonObject(string $text): bool
    {
        $trim = ltrim($text);

        return $trim !== '' && ($trim[0] === '{' || $trim[0] === '[');
    }

    private function looksLikeJsonText(string $text): bool
    {
        return str_starts_with(ltrim($text), '{') || str_starts_with(ltrim($text), '[');
    }

    private function handleTextFrame(string $text): void
    {
        try {
            $parsed = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $cause) {
            $this->emitProtocolError(new APIProtocolError('Malformed JSON in realtime WebSocket frame', [
                'clientRequestId' => $this->clientRequestId,
                'body' => $text,
                'cause' => $cause,
            ]));

            return;
        }
        if (! is_record($parsed) || ! is_string($parsed['type'] ?? null)) {
            $this->emitProtocolError(new APIProtocolError('Realtime WebSocket frame must be a JSON object with a string type', [
                'clientRequestId' => $this->clientRequestId,
                'body' => $parsed,
            ]));

            return;
        }
        $this->pushToIterator(['kind' => 'event', 'event' => $parsed]);
        $caught = $this->invokeListeners($this->eventListeners[$parsed['type']] ?? [], $parsed);
        $caught = $this->invokeListeners($this->wildcardListeners, $parsed, $caught);
        if ($caught !== null) {
            throw $caught;
        }
    }

    private function emitAudio(string $bytes): void
    {
        $caught = $this->invokeListeners($this->audioListeners, $bytes);
        if ($caught !== null) {
            throw $caught;
        }
    }

    private function emitProtocolError(APIProtocolError $error): void
    {
        $this->pushToIterator(['kind' => 'error', 'error' => $error]);
        $caught = $this->invokeListeners($this->errorListeners, $error);
        if ($caught !== null) {
            throw $caught;
        }
    }

    private function handleSocketError(mixed $rawEvent): void
    {
        if ($this->isClosed) {
            return;
        }
        $error = Realtime::connectionErrorFromEvent(
            $rawEvent,
            $this->clientRequestId,
            Realtime::DEFAULT_TRANSPORT_ERROR_MESSAGE,
        );
        $this->pushToIterator(['kind' => 'error', 'error' => $error]);
        $caught = $this->invokeListeners($this->errorListeners, $error);
        if ($caught !== null) {
            throw $caught;
        }
    }

    private function handleClose(mixed $rawEvent): void
    {
        if ($this->isClosed) {
            return;
        }
        $this->isClosed = true;
        $this->ws->removeEventListener('message', $this->onMessageBound);
        $this->ws->removeEventListener('error', $this->onErrorBound);
        $this->ws->removeEventListener('close', $this->onCloseBound);
        $this->eventListeners = [];
        $this->wildcardListeners = [];
        $this->audioListeners = [];
        $this->errorListeners = [];
        $this->closeInfo = Realtime::closeInfoFromEvent($rawEvent);
    }

    /**
     * @param array{kind: 'event', event: array<string, mixed>}|array{kind: 'error', error: APIError} $item
     */
    private function pushToIterator(array $item): void
    {
        if ($item['kind'] === 'error') {
            $this->queue[] = $item;

            return;
        }
        if ($this->maxEventBufferSize <= 0) {
            return;
        }
        if ($this->eventCount >= $this->maxEventBufferSize) {
            foreach ($this->queue as $idx => $queued) {
                if ($queued['kind'] === 'event') {
                    array_splice($this->queue, $idx, 1);
                    $this->eventCount--;
                    break;
                }
            }
        }
        $this->queue[] = $item;
        $this->eventCount++;
    }

    /**
     * @param list<callable> $listeners
     */
    private function invokeListeners(array $listeners, mixed $arg, ?\Throwable $prior = null): ?\Throwable
    {
        $caught = $prior;
        foreach ($listeners as $listener) {
            try {
                $listener($arg);
            } catch (\Throwable $error) {
                $caught ??= $error;
            }
        }

        return $caught;
    }
}
