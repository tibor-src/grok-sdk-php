<?php

declare(strict_types=1);

use TiborSrc\GrokSdkPhp\Grok;
use TiborSrc\GrokSdkPhp\Http\HeaderBag;
use TiborSrc\GrokSdkPhp\Http\HttpRequest;
use TiborSrc\GrokSdkPhp\Http\HttpResponse;
use TiborSrc\GrokSdkPhp\Http\StringSource;

function completedResponse(array $overrides = []): array
{
    $response = [
        'id' => 'resp_123',
        'object' => 'response',
        'created_at' => 1754475266,
        'model' => 'grok-4.6',
        'status' => 'completed',
        'store' => false,
        'incomplete_details' => null,
        'output' => [
            [
                'type' => 'reasoning',
                'id' => 'rs_1',
                'summary' => [['type' => 'summary_text', 'text' => 'think']],
                'encrypted_content' => 'enc_abc',
                'status' => 'completed',
            ],
            [
                'type' => 'message',
                'id' => 'msg_1',
                'role' => 'assistant',
                'status' => 'completed',
                'content' => [['type' => 'output_text', 'text' => 'Hello world', 'annotations' => []]],
            ],
        ],
        'usage' => [
            'input_tokens' => 32,
            'output_tokens' => 9,
            'total_tokens' => 151,
            'input_tokens_details' => ['cached_tokens' => 8, 'extra' => 1],
            'output_tokens_details' => ['reasoning_tokens' => 110],
            'num_sources_used' => 0,
            'num_server_side_tools_used' => 0,
            'cost_in_nano_usd' => 1_500_000_000,
            'cost_in_usd_ticks' => 15_000_000_000,
            'context_details' => ['cached' => true],
        ],
    ];

    foreach ($overrides as $key => $value) {
        $response[$key] = $value;
    }

    return $response;
}

function jsonResponse(mixed $body, int $status = 200, array $headers = []): HttpResponse
{
    $bag = HeaderBag::from(array_merge([
        'content-type' => 'application/json',
        'x-request-id' => 'req_test',
    ], $headers));
    $encoded = $body === null ? '' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    return new HttpResponse($status, $bag, '', $encoded === '' ? null : new StringSource($encoded));
}

function sseResponse(array $events, array $headers = []): HttpResponse
{
    $raw = '';
    foreach ($events as $event) {
        $raw .= 'data: ' . json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n\n";
    }
    $raw .= "data: [DONE]\n\n";
    $bag = HeaderBag::from(array_merge([
        'content-type' => 'text/event-stream',
        'x-request-id' => 'req_test',
    ], $headers));

    return new HttpResponse(200, $bag, '', new StringSource($raw));
}

final class Capture
{
    /** @var list<HttpRequest> */
    public array $requests = [];
}

function mockClient(callable $handler, array $opts = []): array
{
    $capture = new Capture();
    $fetch = function (HttpRequest $request) use ($capture, $handler): HttpResponse {
        $capture->requests[] = $request;

        return $handler($request, count($capture->requests));
    };
    $client = new Grok(array_merge([
        'apiKey' => 'k',
        'maxRetries' => 0,
        'fetch' => $fetch,
    ], $opts));

    return [$client, $capture];
}

/**
 * Sets or clears both API key variables so a key in the shell cannot change a result.
 *
 * @param array{XAI_API_KEY?: string, GROK_API_KEY?: string} $keys
 * @return callable(): void
 */
function stubApiKeys(array $keys = []): callable
{
    $names = ['XAI_API_KEY', 'GROK_API_KEY'];
    $previous = [];
    foreach ($names as $name) {
        $getenv = getenv($name);
        $previous[$name] = [
            'getenv' => $getenv === false ? null : $getenv,
            'getenvSet' => $getenv !== false,
            'env' => $_ENV[$name] ?? null,
            'envSet' => array_key_exists($name, $_ENV),
            'server' => $_SERVER[$name] ?? null,
            'serverSet' => array_key_exists($name, $_SERVER),
        ];
        if (array_key_exists($name, $keys)) {
            putenv($name . '=' . $keys[$name]);
            $_ENV[$name] = $keys[$name];
            $_SERVER[$name] = $keys[$name];
        } else {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }

    return static function () use ($names, $previous): void {
        foreach ($names as $name) {
            $prev = $previous[$name];
            if ($prev['getenvSet']) {
                putenv($name . '=' . $prev['getenv']);
            } else {
                putenv($name);
            }
            if ($prev['envSet']) {
                $_ENV[$name] = $prev['env'];
            } else {
                unset($_ENV[$name]);
            }
            if ($prev['serverSet']) {
                $_SERVER[$name] = $prev['server'];
            } else {
                unset($_SERVER[$name]);
            }
        }
    };
}

function envClient(callable $handler, array $opts = []): array
{
    $capture = new Capture();
    $fetch = function (HttpRequest $request) use ($capture, $handler): HttpResponse {
        $capture->requests[] = $request;

        return $handler($request, count($capture->requests));
    };
    $client = new Grok(array_merge([
        'maxRetries' => 0,
        'fetch' => $fetch,
    ], $opts));

    return [$client, $capture];
}

final class MockRealtimeWebSocket implements \TiborSrc\GrokSdkPhp\RealtimeWebSocket
{
    /** @var list<self> */
    public static array $instances = [];

    public static bool $autoOpen = true;

    public static bool $syncOpen = false;

    public static ?int $initialReadyState = null;

    public static bool $readonlyBinaryType = false;

    public static ?\Throwable $throwOnConstruct = null;

    /** @var array{0: string, 1: mixed}|null */
    public static ?array $pendingConnectEvent = null;

    public static ?\Closure $onFlush = null;

    public readonly string $url;

    public mixed $init;

    public int $readyState = 0;

    private string $binaryTypeValue = 'blob';

    /** @var list<string> */
    public array $sent = [];

    /** @var list<array{code: ?int, reason: ?string}> */
    public array $closeCalls = [];

    /** @var array<string, list<callable(mixed): void>> */
    public array $listeners = [];

    public function __construct(string $url, mixed $init = null)
    {
        if (self::$throwOnConstruct instanceof \Throwable) {
            throw self::$throwOnConstruct;
        }
        $this->url = $url;
        $this->init = $init;
        self::$instances[] = $this;
        if (self::$initialReadyState !== null) {
            $this->readyState = self::$initialReadyState;
        } elseif (self::$syncOpen || self::$autoOpen) {
            $this->readyState = 1;
        }
    }

    public function __get(string $name): mixed
    {
        if ($name === 'binaryType') {
            return $this->binaryTypeValue;
        }

        return null;
    }

    public function __set(string $name, mixed $value): void
    {
        if ($name === 'binaryType') {
            if (self::$readonlyBinaryType) {
                throw new TypeError('binaryType is read-only');
            }
            $this->binaryTypeValue = is_string($value) ? $value : 'blob';
        }
    }

    public function readyState(): int
    {
        return $this->readyState;
    }

    public function send(string $data): void
    {
        $this->sent[] = $data;
    }

    public function close(?int $code = null, ?string $reason = null): void
    {
        $this->closeCalls[] = ['code' => $code, 'reason' => $reason];
        if ($this->readyState === 3) {
            return;
        }
        $this->readyState = 3;
        $this->dispatch('close', [
            'code' => $code ?? 1000,
            'reason' => $reason ?? '',
            'wasClean' => true,
        ]);
    }

    public function addEventListener(string $type, callable $listener): void
    {
        $this->listeners[$type][] = $listener;
    }

    public function removeEventListener(string $type, callable $listener): void
    {
        if (! isset($this->listeners[$type])) {
            return;
        }
        $this->listeners[$type] = array_values(array_filter(
            $this->listeners[$type],
            static fn (callable $existing): bool => $existing !== $listener,
        ));
    }

    public function flushConnect(): void
    {
        if (self::$onFlush instanceof \Closure) {
            (self::$onFlush)($this);
        }
        if (self::$pendingConnectEvent !== null) {
            [$type, $event] = self::$pendingConnectEvent;
            self::$pendingConnectEvent = null;
            if ($type === 'open') {
                $this->emitOpen();
            } elseif ($type === 'error') {
                $this->emitError($event);
            } elseif ($type === 'close') {
                $info = is_array($event) ? $event : [];
                $this->emitClose(
                    is_int($info['code'] ?? null) ? $info['code'] : 1006,
                    is_string($info['reason'] ?? null) ? $info['reason'] : '',
                    is_bool($info['wasClean'] ?? null) ? $info['wasClean'] : false,
                );
            }
        }
    }

    public function emitOpen(): void
    {
        $this->readyState = 1;
        $this->dispatch('open', []);
    }

    public function emitMessage(mixed $data): void
    {
        $this->dispatch('message', ['data' => $data]);
    }

    public function emitJson(mixed $payload): void
    {
        $this->emitMessage(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function emitError(mixed $event = null): void
    {
        if ($event instanceof Throwable) {
            $this->dispatch('error', ['error' => $event, 'message' => $event->getMessage()]);

            return;
        }
        $this->dispatch('error', $event ?? new Error('socket failed'));
    }

    public function emitClose(int $code = 1000, string $reason = '', bool $wasClean = true): void
    {
        $this->readyState = 3;
        $this->dispatch('close', ['code' => $code, 'reason' => $reason, 'wasClean' => $wasClean]);
    }

    public static function reset(): void
    {
        self::$instances = [];
        self::$autoOpen = true;
        self::$syncOpen = false;
        self::$initialReadyState = null;
        self::$readonlyBinaryType = false;
        self::$throwOnConstruct = null;
        self::$pendingConnectEvent = null;
        self::$onFlush = null;
    }

    private function dispatch(string $type, mixed $event): void
    {
        foreach ($this->listeners[$type] ?? [] as $listener) {
            $listener($event);
        }
    }
}
