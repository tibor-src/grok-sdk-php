<?php

declare(strict_types=1);

namespace TiborSrc\GrokSdkPhp;

/**
 * Minimal WebSocket instance compatible with the realtime client. Tests inject a mock;
 * production uses {@see StreamRealtimeWebSocket}.
 */
interface RealtimeWebSocket
{
    public const CONNECTING = 0;

    public const OPEN = 1;

    public const CLOSING = 2;

    public const CLOSED = 3;

    public function readyState(): int;

    public function send(string $data): void;

    public function close(?int $code = null, ?string $reason = null): void;

    /** @param callable(mixed): void $listener */
    public function addEventListener(string $type, callable $listener): void;

    /** @param callable(mixed): void $listener */
    public function removeEventListener(string $type, callable $listener): void;
}

/**
 * RFC 6455 WebSocket client over PHP streams. Used when `connect()` / `connectRealtime()`
 * is not given a custom `WebSocket` option.
 */
final class StreamRealtimeWebSocket implements RealtimeWebSocket
{
    public const GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    private $socket = null;

    private int $state = self::CONNECTING;

    public string $binaryType = 'arraybuffer';

    public readonly string $url;

    /** @var array<string, list<callable(mixed): void>> */
    private array $listeners = [];

    private string $readBuffer = '';

    /** @param mixed $init Protocols list, or `{headers, protocols, timeout}` options. */
    public function __construct(string $url, mixed $init = null)
    {
        $this->url = $url;
        $headers = [];
        $protocols = [];
        $timeoutMs = 30_000;
        if (is_string($init) && $init !== '') {
            $protocols = [$init];
        } elseif (is_array($init)) {
            if ($init !== [] && array_is_list($init) && is_string($init[0] ?? null)) {
                foreach ($init as $item) {
                    if (is_string($item) && $item !== '') {
                        $protocols[] = $item;
                    }
                }
            } else {
                if (isset($init['headers']) && is_array($init['headers'])) {
                    foreach ($init['headers'] as $name => $value) {
                        $headers[(string) $name] = (string) $value;
                    }
                }
                if (isset($init['protocols'])) {
                    $items = is_array($init['protocols']) ? $init['protocols'] : [$init['protocols']];
                    foreach ($items as $item) {
                        if (is_string($item) && $item !== '') {
                            $protocols[] = $item;
                        }
                    }
                }
                if (isset($init['timeout']) && is_numeric($init['timeout'])) {
                    $timeoutMs = (int) $init['timeout'];
                }
            }
        }
        $this->handshake($url, $headers, $protocols, $timeoutMs);
    }

    public function readyState(): int
    {
        return $this->state;
    }

    public function send(string $data): void
    {
        $this->writeFrame(0x1, $data);
    }

    public function sendBinary(string $data): void
    {
        $this->writeFrame(0x2, $data);
    }

    public function close(?int $code = null, ?string $reason = null): void
    {
        if ($this->state === self::CLOSED) {
            return;
        }
        $closeCode = $code ?? 1000;
        $closeReason = $reason ?? '';
        if ($this->state === self::CONNECTING || $this->state === self::OPEN) {
            $payload = pack('n', $closeCode) . $closeReason;
            try {
                $this->writeFrame(0x8, $payload);
            } catch (\Throwable) {
                // ignore send failures during close
            }
        }
        $this->state = self::CLOSED;
        $this->closeSocket();
        $this->dispatch('close', [
            'code' => $closeCode,
            'reason' => $closeReason,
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

    /**
     * Read one WebSocket message, ping, or close. Used by {@see RealtimeConnection} while iterating.
     */
    public function receive(?float $deadline = null): void
    {
        if ($this->state !== self::OPEN && $this->state !== self::CLOSING) {
            return;
        }
        while (true) {
            $frame = $this->readFrame($deadline);
            if ($frame === null) {
                $this->shutdown(1006, '', false);
                $this->dispatch('error', ['message' => 'WebSocket connection error']);
                $this->dispatch('close', ['code' => 1006, 'reason' => '', 'wasClean' => false]);

                return;
            }
            $opcode = $frame['opcode'];
            $payload = $frame['payload'];
            if ($opcode === 0x9) {
                $this->writeFrame(0xA, $payload);

                continue;
            }
            if ($opcode === 0xA) {
                continue;
            }
            if ($opcode === 0x8) {
                $code = 1005;
                $reason = '';
                if (strlen($payload) >= 2) {
                    $unpacked = unpack('ncode', substr($payload, 0, 2));
                    $code = is_array($unpacked) ? (int) $unpacked['code'] : 1005;
                    $reason = substr($payload, 2);
                }
                $this->shutdown($code, $reason, true);
                $this->dispatch('close', ['code' => $code, 'reason' => $reason, 'wasClean' => true]);

                return;
            }
            if ($opcode === 0x1) {
                $this->dispatch('message', ['data' => $payload]);

                return;
            }
            if ($opcode === 0x2) {
                $this->dispatch('message', ['data' => $payload, 'binary' => true]);

                return;
            }
        }
    }

    /** @param array<string, string> $headers
     * @param list<string> $protocols
     */
    private function handshake(string $url, array $headers, array $protocols, int $timeoutMs): void
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            throw new APIConnectionError('Invalid realtime WebSocket URL');
        }
        $scheme = strtolower((string) $parts['scheme']);
        $host = (string) $parts['host'];
        $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $tls = $scheme === 'wss';
        $port = isset($parts['port']) ? (int) $parts['port'] : ($tls ? 443 : 80);
        $timeoutSec = max(1, (int) ceil($timeoutMs / 1000));
        $remote = ($tls ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $context = stream_context_create($tls ? [
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'SNI_enabled' => true,
                'peer_name' => $host,
            ],
        ] : []);
        $socket = @stream_socket_client(
            $remote,
            $errno,
            $errstr,
            $timeoutSec,
            STREAM_CLIENT_CONNECT,
            $context,
        );
        if ($socket === false) {
            throw new APIConnectionError(
                $errstr !== '' ? $errstr : 'Realtime WebSocket connection failed before opening; check your API key or client secret, model, and network access',
            );
        }
        stream_set_timeout($socket, $timeoutSec);
        $this->socket = $socket;
        $key = base64_encode(random_bytes(16));
        $hostHeader = $host . (($tls && $port !== 443) || (! $tls && $port !== 80) ? ':' . $port : '');
        $lines = [
            'GET ' . $path . ' HTTP/1.1',
            'Host: ' . $hostHeader,
            'Upgrade: websocket',
            'Connection: Upgrade',
            'Sec-WebSocket-Key: ' . $key,
            'Sec-WebSocket-Version: 13',
        ];
        if ($protocols !== []) {
            $lines[] = 'Sec-WebSocket-Protocol: ' . implode(', ', $protocols);
        }
        foreach ($headers as $name => $value) {
            if (strcasecmp($name, 'host') === 0 || strcasecmp($name, 'upgrade') === 0 || strcasecmp($name, 'connection') === 0) {
                continue;
            }
            $lines[] = $name . ': ' . $value;
        }
        $request = implode("\r\n", $lines) . "\r\n\r\n";
        if (fwrite($socket, $request) === false) {
            $this->closeSocket();
            throw new APIConnectionError('Realtime WebSocket connection failed before opening; check your API key or client secret, model, and network access');
        }
        $raw = $this->readHttpHeaders($socket);
        $headerEnd = strpos($raw, "\r\n\r\n");
        $head = $headerEnd === false ? $raw : substr($raw, 0, $headerEnd);
        if ($headerEnd !== false) {
            $this->readBuffer = substr($raw, $headerEnd + 4);
        }
        if (! preg_match('/^HTTP\/\d\.\d\s+101\b/i', $head)) {
            $this->closeSocket();
            throw new APIConnectionError('Realtime WebSocket connection failed before opening; check your API key or client secret, model, and network access');
        }
        $expected = base64_encode(sha1($key . self::GUID, true));
        if (! preg_match('/^Sec-WebSocket-Accept:\s*(.+)$/im', $head, $match) || trim($match[1]) !== $expected) {
            $this->closeSocket();
            throw new APIConnectionError('Realtime WebSocket connection failed before opening; check your API key or client secret, model, and network access');
        }
        $this->state = self::OPEN;
        stream_set_timeout($socket, 0, 200_000);
        stream_set_blocking($socket, false);
    }

    /** @param resource $socket */
    private function readHttpHeaders($socket): string
    {
        $raw = '';
        while (! str_contains($raw, "\r\n\r\n")) {
            $chunk = fread($socket, 8192);
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($socket);
                if (($meta['timed_out'] ?? false) === true) {
                    $this->closeSocket();
                    throw new TimeoutError('WebSocket connection timed out');
                }
                if ($chunk === false || feof($socket)) {
                    $this->closeSocket();
                    throw new APIConnectionError('Realtime WebSocket connection failed before opening; check your API key or client secret, model, and network access');
                }
                usleep(10_000);

                continue;
            }
            $raw .= $chunk;
            if (strlen($raw) > 65_536) {
                $this->closeSocket();
                throw new APIConnectionError('Realtime WebSocket connection failed before opening; check your API key or client secret, model, and network access');
            }
        }

        return $raw;
    }

    private function writeFrame(int $opcode, string $payload): void
    {
        if (! is_resource($this->socket) || $this->state === self::CLOSED) {
            throw new APIConnectionError('Cannot send event: WebSocket is not open');
        }
        $length = strlen($payload);
        $header = chr(0x80 | $opcode);
        if ($length < 126) {
            $header .= chr(0x80 | $length);
        } elseif ($length < 65536) {
            $header .= chr(0x80 | 126) . pack('n', $length);
        } else {
            $header .= chr(0x80 | 127) . pack('J', $length);
        }
        $mask = random_bytes(4);
        $masked = '';
        for ($i = 0; $i < $length; $i++) {
            $masked .= $payload[$i] ^ $mask[$i % 4];
        }
        $written = fwrite($this->socket, $header . $mask . $masked);
        if ($written === false) {
            throw new APIConnectionError('WebSocket connection error');
        }
    }

    /** @return array{opcode: int, payload: string}|null */
    private function readFrame(?float $deadline): ?array
    {
        $header = $this->readBytes(2, $deadline);
        if ($header === null) {
            return null;
        }
        $opcode = ord($header[0]) & 0x0F;
        $second = ord($header[1]);
        $masked = ($second & 0x80) !== 0;
        $len = $second & 0x7F;
        if ($len === 126) {
            $ext = $this->readBytes(2, $deadline);
            if ($ext === null) {
                return null;
            }
            $unpacked = unpack('nlen', $ext);
            $len = is_array($unpacked) ? (int) $unpacked['len'] : 0;
        } elseif ($len === 127) {
            $ext = $this->readBytes(8, $deadline);
            if ($ext === null) {
                return null;
            }
            $unpacked = unpack('Jlen', $ext);
            $len = is_array($unpacked) ? (int) $unpacked['len'] : 0;
        }
        $mask = '';
        if ($masked) {
            $maskBytes = $this->readBytes(4, $deadline);
            if ($maskBytes === null) {
                return null;
            }
            $mask = $maskBytes;
        }
        $payload = $len > 0 ? $this->readBytes($len, $deadline) : '';
        if ($payload === null) {
            return null;
        }
        if ($masked) {
            $out = '';
            for ($i = 0, $n = strlen($payload); $i < $n; $i++) {
                $out .= $payload[$i] ^ $mask[$i % 4];
            }
            $payload = $out;
        }

        return ['opcode' => $opcode, 'payload' => $payload];
    }

    private function readBytes(int $need, ?float $deadline): ?string
    {
        while (strlen($this->readBuffer) < $need) {
            if (! is_resource($this->socket)) {
                return null;
            }
            if ($deadline !== null && microtime(true) >= $deadline) {
                throw new TimeoutError('WebSocket connection timed out');
            }
            $chunk = fread($this->socket, 8192);
            if ($chunk === false) {
                return null;
            }
            if ($chunk === '') {
                if (feof($this->socket)) {
                    return null;
                }
                $read = [$this->socket];
                $write = null;
                $except = null;
                $remaining = 0.2;
                if ($deadline !== null) {
                    $remaining = max(0.0, $deadline - microtime(true));
                    if ($remaining <= 0) {
                        throw new TimeoutError('WebSocket connection timed out');
                    }
                }
                $sec = (int) $remaining;
                $usec = (int) (($remaining - $sec) * 1_000_000);
                stream_select($read, $write, $except, $sec, $usec);

                continue;
            }
            $this->readBuffer .= $chunk;
        }
        $out = substr($this->readBuffer, 0, $need);
        $this->readBuffer = substr($this->readBuffer, $need);

        return $out;
    }

    private function shutdown(int $code, string $reason, bool $wasClean): void
    {
        $this->state = self::CLOSED;
        $this->closeSocket();
        unset($code, $reason, $wasClean);
    }

    private function closeSocket(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
        $this->socket = null;
        $this->state = self::CLOSED;
    }

    private function dispatch(string $type, mixed $event): void
    {
        foreach ($this->listeners[$type] ?? [] as $listener) {
            $listener($event);
        }
    }
}
