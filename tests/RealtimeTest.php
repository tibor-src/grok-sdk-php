<?php

declare(strict_types=1);

use TiborSrc\GrokSdkPhp\APIConnectionError;
use TiborSrc\GrokSdkPhp\APIProtocolError;
use TiborSrc\GrokSdkPhp\AbortError;
use TiborSrc\GrokSdkPhp\Grok;
use TiborSrc\GrokSdkPhp\Http\AbortController;
use TiborSrc\GrokSdkPhp\Http\Blob;
use TiborSrc\GrokSdkPhp\RealtimeConnection;
use TiborSrc\GrokSdkPhp\TimeoutError;

use function TiborSrc\GrokSdkPhp\buildRealtimeURL;
use function TiborSrc\GrokSdkPhp\connectRealtime;
use function TiborSrc\GrokSdkPhp\isKnownRealtimeServerEventType;

beforeEach(function () {
    MockRealtimeWebSocket::reset();
});

afterEach(function () {
    MockRealtimeWebSocket::reset();
});

it('converts https and http base URLs and appends query parameters', function () {
    expect(buildRealtimeURL('https://api.grok.com/v1'))->toBe('wss://api.grok.com/v1/realtime');
    expect(buildRealtimeURL('https://api.grok.com/v1/'))->toBe('wss://api.grok.com/v1/realtime');
    expect(buildRealtimeURL('http://localhost:8080/v1'))->toBe('ws://localhost:8080/v1/realtime');
    expect(buildRealtimeURL('wss://custom.x.ai/v1'))->toBe('wss://custom.x.ai/v1/realtime');
    expect(buildRealtimeURL('ws://127.0.0.1:9000/v1'))->toBe('ws://127.0.0.1:9000/v1/realtime');

    $withParams = buildRealtimeURL('https://api.grok.com/v1', [
        'model' => 'grok-voice-latest',
        'call_id' => 'call_123',
        'conversation_id' => 'conv_456',
        'reasoning' => ['effort' => 'none'],
    ]);
    expect($withParams)->toStartWith('wss://api.grok.com/v1/realtime?');
    expect($withParams)->toContain('model=grok-voice-latest');
    expect($withParams)->toContain('call_id=call_123');
    expect($withParams)->toContain('conversation_id=conv_456');
    expect($withParams)->toContain('reasoning.effort=none');
});

it('rejects unsupported realtime URL protocols', function () {
    expect(fn () => buildRealtimeURL('ftp://api.grok.com/v1'))->toThrow(TypeError::class);
});

it('sends Authorization and SDK headers via WebSocket init options', function () {
    $client = new Grok([
        'apiKey' => 'server-api-key',
        'baseURL' => 'https://api.grok.com/v1',
        'defaultHeaders' => ['X-Team' => 'voice-eng', 'X-Override' => 'from-default'],
        'maxRetries' => 0,
        'fetch' => fn () => jsonResponse([]),
    ]);

    $conn = $client->voice->realtime->connect([
        'model' => 'grok-voice-latest',
        'call_id' => 'call_abc',
        'conversation_id' => 'conv_xyz',
        'reasoning' => ['effort' => 'high'],
        'headers' => ['X-Override' => 'from-call'],
        'WebSocket' => MockRealtimeWebSocket::class,
    ]);

    expect($conn)->toBeInstanceOf(RealtimeConnection::class);
    expect($conn->isOpen)->toBeTrue();
    expect($conn->readyState)->toBe(1);

    $ws = MockRealtimeWebSocket::$instances[0];
    expect($ws->binaryType)->toBe('arraybuffer');
    expect($ws->url)->toBe(
        'wss://api.grok.com/v1/realtime?model=grok-voice-latest&call_id=call_abc&conversation_id=conv_xyz&reasoning.effort=high',
    );
    expect($conn->url)->toBe($ws->url);

    $headers = $ws->init['headers'];
    expect($headers['authorization'])->toBe('Bearer server-api-key');
    expect($headers['x-team'])->toBe('voice-eng');
    expect($headers['x-override'])->toBe('from-call');
    expect($headers['x-client-request-id'])->toMatch('/^[0-9a-f-]{36}$/i');
    expect($headers['xai-sdk-version'])->toBe('php/' . \TiborSrc\GrokSdkPhp\SDK_VERSION);
    expect($headers['xai-sdk-language'])->toStartWith('php/');
    expect($headers['user-agent'])->toBe(\TiborSrc\GrokSdkPhp\SDK_USER_AGENT);
});

it('authenticates connectRealtime via xai-client-secret subprotocol', function () {
    $conn = connectRealtime([
        'clientSecret' => 'test-placeholder',
        'model' => 'grok-voice-latest',
        'conversation_id' => 'conv_1',
        'reasoning' => ['effort' => 'none'],
        'WebSocket' => MockRealtimeWebSocket::class,
    ]);

    $ws = MockRealtimeWebSocket::$instances[0];
    expect($ws->url)->toBe(
        'wss://api.grok.com/v1/realtime?model=grok-voice-latest&conversation_id=conv_1&reasoning.effort=none',
    );
    expect($ws->init)->toBe(['xai-client-secret.test-placeholder']);
    expect($conn->isOpen)->toBeTrue();
});

it('accepts the ClientSecret object from clientSecrets.create()', function () {
    $conn = connectRealtime([
        'clientSecret' => ['value' => 'xai-realtime-client-secret-abc', 'expires_at' => 1_750_000_000],
        'baseURL' => 'http://localhost:8080/v1/',
        'WebSocket' => MockRealtimeWebSocket::class,
    ]);

    $ws = MockRealtimeWebSocket::$instances[0];
    expect($ws->url)->toBe('ws://localhost:8080/v1/realtime');
    expect($ws->init)->toBe(['xai-client-secret.xai-realtime-client-secret-abc']);
    $conn->close();
    $conn->waitClosed();
});

it('refuses an API key on connectRealtime()', function () {
    expect(fn () => connectRealtime([
        'clientSecret' => 'sec',
        'apiKey' => 'xai-secret-key',
        'WebSocket' => MockRealtimeWebSocket::class,
    ]))->toThrow(RuntimeException::class, 'connectRealtime() authenticates with a clientSecret');
    expect(MockRealtimeWebSocket::$instances)->toHaveCount(0);
});

it('trims clientSecret and rejects invalid subprotocol tokens without echoing them', function () {
    $conn = connectRealtime([
        'clientSecret' => '  test_placeholder.value  ',
        'WebSocket' => MockRealtimeWebSocket::class,
    ]);
    expect(MockRealtimeWebSocket::$instances[0]->init)->toBe(['xai-client-secret.test_placeholder.value']);
    $conn->close();

    foreach (['', '   ', ['value' => ''], null] as $bad) {
        expect(fn () => connectRealtime([
            'clientSecret' => $bad,
            'WebSocket' => MockRealtimeWebSocket::class,
        ]))->toThrow(TypeError::class);
    }

    $before = count(MockRealtimeWebSocket::$instances);
    foreach (['secret with space', 'secret,comma', 'secret;semi', "secret\r\nX-Injected: 1", "secret\u{00e9}"] as $badToken) {
        expect(fn () => connectRealtime([
            'clientSecret' => $badToken,
            'WebSocket' => MockRealtimeWebSocket::class,
        ]))->toThrow(TypeError::class);
        try {
            connectRealtime([
                'clientSecret' => $badToken,
                'WebSocket' => MockRealtimeWebSocket::class,
            ]);
        } catch (TypeError $err) {
            expect($err->getMessage())->not->toContain($badToken);
        }
    }
    expect(MockRealtimeWebSocket::$instances)->toHaveCount($before);
});

it('serializes client events and sends raw binary audio frames', function () {
    $conn = connectRealtime(['clientSecret' => 'sec', 'WebSocket' => MockRealtimeWebSocket::class]);
    $ws = MockRealtimeWebSocket::$instances[0];

    $conn->send([
        'type' => 'session.update',
        'session' => [
            'voice' => 'eve',
            'instructions' => 'Be concise.',
            'turn_detection' => ['type' => 'server_vad', 'idle_timeout_ms' => 10_000],
            'resumption' => ['enabled' => true],
            'replace' => ['Acme Mobile' => 'Acme Mobull'],
            'audio' => [
                'input' => [
                    'format' => ['type' => 'audio/pcm', 'rate' => 24000],
                    'transport' => 'binary',
                    'transcription' => ['model' => 'grok-transcribe', 'language_hint' => 'en', 'keyterms' => ['Grok']],
                ],
                'output' => ['format' => ['type' => 'audio/opus', 'ptime_ms' => 20], 'transport' => 'binary', 'speed' => 1.1],
            ],
            'tools' => [
                ['type' => 'web_search', 'allowed_domains' => ['x.ai']],
                ['type' => 'x_search', 'allowed_x_handles' => ['xai']],
                ['type' => 'file_search', 'vector_store_ids' => ['col_1'], 'max_num_results' => 5],
                ['type' => 'mcp', 'server_label' => 'docs', 'server_url' => 'https://mcp.example.com/mcp'],
                [
                    'type' => 'function',
                    'name' => 'get_weather',
                    'description' => 'Get weather',
                    'parameters' => ['type' => 'object', 'properties' => ['location' => ['type' => 'string']]],
                ],
            ],
        ],
    ]);
    $conn->send([
        'type' => 'conversation.item.create',
        'item' => [
            'type' => 'message',
            'role' => 'user',
            'content' => [['type' => 'input_text', 'text' => 'Hello']],
        ],
    ]);
    $conn->send([
        'type' => 'conversation.item.create',
        'item' => [
            'type' => 'force_message',
            'role' => 'assistant',
            'interruptible' => false,
            'content' => [['type' => 'output_text', 'text' => 'This call is being recorded.']],
        ],
    ]);
    $conn->send(['type' => 'response.create', 'response' => ['metadata' => ['turn' => '1']]]);
    $pcm = pack('v*', 0, 1024, 65536 - 1024);
    $conn->sendAudio($pcm);

    expect($ws->sent)->toHaveCount(5);
    expect(json_decode($ws->sent[0], true)['session']['voice'])->toBe('eve');
    expect(json_decode($ws->sent[0], true)['session']['resumption']['enabled'])->toBeTrue();
    expect(json_decode($ws->sent[0], true)['session']['audio']['output']['format'])->toBe([
        'type' => 'audio/opus',
        'ptime_ms' => 20,
    ]);
    expect(json_decode($ws->sent[2], true)['item']['type'])->toBe('force_message');
    expect($ws->sent[4])->toBe($pcm);

    $ws->emitClose(1000, 'done', true);
    expect(fn () => $conn->send(['type' => 'response.create']))->toThrow(APIConnectionError::class);
    expect(fn () => $conn->sendAudio($pcm))->toThrow(APIConnectionError::class);
});

it('delivers typed events, aliases, and unknown events to on() and iteration', function () {
    expect(isKnownRealtimeServerEventType('conversation.item.created'))->toBeTrue();
    expect(isKnownRealtimeServerEventType('response.audio.delta'))->toBeTrue();
    expect(isKnownRealtimeServerEventType('conversation.item.future_event'))->toBeFalse();

    $conn = connectRealtime(['clientSecret' => 'sec', 'WebSocket' => MockRealtimeWebSocket::class]);
    $ws = MockRealtimeWebSocket::$instances[0];

    $deltas = [];
    $legacyDeltas = [];
    $createdItemIds = [];
    $allTypes = [];
    $futureEvents = [];

    $offDelta = $conn->on('response.output_audio.delta', function (array $event) use (&$deltas, &$offDelta): void {
        $deltas[] = $event['delta'];
        ($offDelta)();
    });
    $offLegacyDelta = $conn->on('response.audio.delta', function (array $event) use (&$legacyDeltas): void {
        $legacyDeltas[] = $event['delta'];
    });
    $offItemCreated = $conn->on('conversation.item.created', function (array $event) use (&$createdItemIds): void {
        $createdItemIds[] = $event['item']['id'];
    });
    $offAll = $conn->on('*', function (array $event) use (&$allTypes): void {
        $allTypes[] = $event['type'];
    });
    $offFuture = $conn->on('conversation.item.future_event', function (array $event) use (&$futureEvents): void {
        $futureEvents[] = $event;
    });

    $ws->emitJson([
        'type' => 'response.output_audio.delta',
        'response_id' => 'resp_1',
        'item_id' => 'msg_1',
        'delta' => 'chunk1',
    ]);
    $ws->emitJson([
        'type' => 'response.output_audio.delta',
        'response_id' => 'resp_1',
        'item_id' => 'msg_1',
        'delta' => 'chunk2',
    ]);
    $ws->emitJson([
        'type' => 'response.audio.delta',
        'response_id' => 'resp_1',
        'item_id' => 'msg_1',
        'delta' => 'legacy1',
    ]);
    $ws->emitJson([
        'type' => 'conversation.item.created',
        'item' => [
            'id' => 'msg_replayed',
            'type' => 'message',
            'role' => 'user',
            'content' => [['type' => 'input_text', 'text' => 'prior turn']],
        ],
    ]);
    $ws->emitJson(['type' => 'conversation.item.future_event', 'item_id' => 'x']);

    ($offDelta)();
    ($offLegacyDelta)();
    ($offItemCreated)();
    ($offAll)();
    ($offFuture)();

    $ws->emitJson(['type' => 'input_audio_buffer.cleared']);
    $ws->emitClose(1000, 'done', true);

    $iterated = [];
    foreach ($conn as $event) {
        $iterated[] = $event;
    }

    expect($deltas)->toBe(['chunk1']);
    expect($legacyDeltas)->toBe(['legacy1']);
    expect($createdItemIds)->toBe(['msg_replayed']);
    expect($allTypes)->toBe([
        'response.output_audio.delta',
        'response.output_audio.delta',
        'response.audio.delta',
        'conversation.item.created',
        'conversation.item.future_event',
    ]);
    expect($futureEvents)->toBe([['type' => 'conversation.item.future_event', 'item_id' => 'x']]);
    expect($iterated[4])->toBe(['type' => 'conversation.item.future_event', 'item_id' => 'x']);
});

it('recognizes SIP output_audio_buffer server events and delivers them to typed listeners and iteration', function () {
    expect(isKnownRealtimeServerEventType('output_audio_buffer.started'))->toBeTrue();
    expect(isKnownRealtimeServerEventType('output_audio_buffer.stopped'))->toBeTrue();
    expect(isKnownRealtimeServerEventType('output_audio_buffer.cleared'))->toBeTrue();

    $conn = connectRealtime(['clientSecret' => 'sec', 'WebSocket' => MockRealtimeWebSocket::class]);
    $ws = MockRealtimeWebSocket::$instances[0];

    $started = [];
    $stopped = [];
    $cleared = [];
    $allTypes = [];

    $offStarted = $conn->on('output_audio_buffer.started', function (array $event) use (&$started): void {
        $started[] = ['event_id' => $event['event_id'] ?? null, 'response_id' => $event['response_id']];
    });
    $offStopped = $conn->on('output_audio_buffer.stopped', function (array $event) use (&$stopped): void {
        $stopped[] = ['event_id' => $event['event_id'] ?? null, 'response_id' => $event['response_id']];
    });
    $offCleared = $conn->on('output_audio_buffer.cleared', function (array $event) use (&$cleared): void {
        $cleared[] = ['event_id' => $event['event_id'] ?? null, 'response_id' => $event['response_id']];
    });
    $offAll = $conn->on('*', function (array $event) use (&$allTypes): void {
        $allTypes[] = $event['type'];
    });

    $ws->emitJson([
        'event_id' => 'event_buf01',
        'type' => 'output_audio_buffer.started',
        'response_id' => 'resp_001',
    ]);
    $ws->emitJson([
        'event_id' => 'event_buf02',
        'type' => 'output_audio_buffer.stopped',
        'response_id' => 'resp_001',
    ]);
    $ws->emitJson([
        'type' => 'output_audio_buffer.cleared',
        'response_id' => 'resp_002',
    ]);

    ($offStarted)();
    ($offStopped)();
    ($offCleared)();
    ($offAll)();

    $ws->emitJson([
        'event_id' => 'event_buf04',
        'type' => 'output_audio_buffer.started',
        'response_id' => 'resp_003',
    ]);
    $ws->emitClose(1000, 'done', true);

    $iterated = [];
    foreach ($conn as $event) {
        $iterated[] = $event;
    }

    expect($started)->toBe([['event_id' => 'event_buf01', 'response_id' => 'resp_001']]);
    expect($stopped)->toBe([['event_id' => 'event_buf02', 'response_id' => 'resp_001']]);
    expect($cleared)->toBe([['event_id' => null, 'response_id' => 'resp_002']]);
    expect($allTypes)->toBe([
        'output_audio_buffer.started',
        'output_audio_buffer.stopped',
        'output_audio_buffer.cleared',
    ]);
    expect($iterated)->toBe([
        [
            'event_id' => 'event_buf01',
            'type' => 'output_audio_buffer.started',
            'response_id' => 'resp_001',
        ],
        [
            'event_id' => 'event_buf02',
            'type' => 'output_audio_buffer.stopped',
            'response_id' => 'resp_001',
        ],
        [
            'type' => 'output_audio_buffer.cleared',
            'response_id' => 'resp_002',
        ],
        [
            'event_id' => 'event_buf04',
            'type' => 'output_audio_buffer.started',
            'response_id' => 'resp_003',
        ],
    ]);
});

it('recognizes ping server events and delivers them to on("ping")', function () {
    expect(isKnownRealtimeServerEventType('ping'))->toBeTrue();

    $conn = connectRealtime(['clientSecret' => 'sec', 'WebSocket' => MockRealtimeWebSocket::class]);
    $ws = MockRealtimeWebSocket::$instances[0];

    $pings = [];
    $off = $conn->on('ping', function (array $event) use (&$pings): void {
        $pings[] = ['event_id' => $event['event_id'] ?? null, 'timestamp' => $event['timestamp'] ?? null];
    });

    $ws->emitJson(['type' => 'ping', 'event_id' => 'evt_ping_1', 'timestamp' => 1_700_000_000]);
    ($off)();
    $ws->emitJson(['type' => 'ping', 'event_id' => 'evt_ping_2', 'timestamp' => 1_700_000_030]);
    $ws->emitClose(1000, 'done', true);

    $iterated = [];
    foreach ($conn as $event) {
        $iterated[] = $event;
    }

    expect($pings)->toBe([['event_id' => 'evt_ping_1', 'timestamp' => 1_700_000_000]]);
    expect($iterated)->toBe([
        ['type' => 'ping', 'event_id' => 'evt_ping_1', 'timestamp' => 1_700_000_000],
        ['type' => 'ping', 'event_id' => 'evt_ping_2', 'timestamp' => 1_700_000_030],
    ]);
});

it('isolates listener exceptions and clears listeners on close', function () {
    $conn = connectRealtime(['clientSecret' => 'sec', 'WebSocket' => MockRealtimeWebSocket::class]);
    $ws = MockRealtimeWebSocket::$instances[0];

    $seen = [];
    $conn->on('input_audio_buffer.cleared', function (): void {
        throw new RuntimeException('listener 1 failed');
    });
    $conn->on('input_audio_buffer.cleared', function () use (&$seen): void {
        $seen[] = 'typed-2';
    });
    $conn->on('*', function () use (&$seen): void {
        $seen[] = 'wildcard';
    });

    expect(fn () => $ws->emitJson(['type' => 'input_audio_buffer.cleared', 'event_id' => 'e1']))
        ->toThrow(RuntimeException::class, 'listener 1 failed');
    expect($seen)->toBe(['typed-2', 'wildcard']);

    $iterated = [];
    foreach ($conn as $event) {
        $iterated[] = $event;
        break;
    }
    expect($iterated[0]['type'])->toBe('input_audio_buffer.cleared');

    $audioSeen = [];
    $conn->onAudio(function (): void {
        throw new RuntimeException('audio listener failed');
    });
    $conn->onAudio(function (string $bytes) use (&$audioSeen): void {
        $audioSeen[] = strlen($bytes);
    });
    expect(fn () => $ws->emitMessage("\x01\x02"))->toThrow(RuntimeException::class, 'audio listener failed');
    expect($audioSeen)->toBe([2]);

    $errorSeen = [];
    $conn->onError(function (): void {
        throw new RuntimeException('error listener failed');
    });
    $conn->onError(function (\TiborSrc\GrokSdkPhp\APIError $err) use (&$errorSeen): void {
        $errorSeen[] = $err->getMessage();
    });
    expect(fn () => $ws->emitMessage('{bad'))->toThrow(RuntimeException::class, 'error listener failed');
    expect($errorSeen)->toHaveCount(1);

    $ws->emitClose(1000, 'done', true);
    $conn->waitClosed();

    $offEvent = $conn->on('error', function (): void {});
    $offAudio = $conn->onAudio(function (): void {});
    $offErr = $conn->onError(function (): void {});
    ($offEvent)();
    ($offAudio)();
    ($offErr)();
});

it('keeps newer listeners when an unsubscribe function is called again', function () {
    $conn = connectRealtime(['clientSecret' => 'sec', 'WebSocket' => MockRealtimeWebSocket::class]);
    $ws = MockRealtimeWebSocket::$instances[0];

    $seen = [];
    $offFirst = $conn->on('input_audio_buffer.cleared', function () use (&$seen): void {
        $seen[] = 'first';
    });
    ($offFirst)();
    $conn->on('input_audio_buffer.cleared', function () use (&$seen): void {
        $seen[] = 'second';
    });
    $conn->on('input_audio_buffer.cleared', function () use (&$seen): void {
        $seen[] = 'third';
    });
    ($offFirst)();

    $ws->emitJson(['type' => 'input_audio_buffer.cleared', 'event_id' => 'e1']);
    expect($seen)->toBe(['second', 'third']);

    $audioSeen = [];
    $offAudioFirst = $conn->onAudio(function () use (&$audioSeen): void {
        $audioSeen[] = 'first';
    });
    ($offAudioFirst)();
    $conn->onAudio(function () use (&$audioSeen): void {
        $audioSeen[] = 'second';
    });
    $conn->onAudio(function () use (&$audioSeen): void {
        $audioSeen[] = 'third';
    });
    ($offAudioFirst)();

    $ws->emitMessage("\x01");
    expect($audioSeen)->toBe(['second', 'third']);
});

it('sends ptime_ms on audio/opus output in session.update', function () {
    $conn = connectRealtime(['clientSecret' => 'sec', 'WebSocket' => MockRealtimeWebSocket::class]);
    $ws = MockRealtimeWebSocket::$instances[0];

    foreach ([10, 20] as $ptimeMs) {
        $conn->send([
            'type' => 'session.update',
            'session' => [
                'audio' => [
                    'output' => [
                        'format' => ['type' => 'audio/opus', 'ptime_ms' => $ptimeMs],
                        'transport' => 'binary',
                    ],
                ],
            ],
        ]);
    }

    expect(json_decode($ws->sent[0], true)['session']['audio']['output']['format']['ptime_ms'])->toBe(10);
    expect(json_decode($ws->sent[1], true)['session']['audio']['output']['format']['ptime_ms'])->toBe(20);
});

it('delivers binary audio frames to onAudio() from strings and Blob', function () {
    $conn = connectRealtime(['clientSecret' => 'sec', 'WebSocket' => MockRealtimeWebSocket::class]);
    $ws = MockRealtimeWebSocket::$instances[0];

    $chunks = [];
    $off = $conn->onAudio(function (string $bytes) use (&$chunks): void {
        $chunks[] = array_values(unpack('C*', $bytes) ?: []);
    });

    $ws->emitMessage("\x01\x02\x03");
    $ws->emitMessage(new Blob("\x07\x08"));

    expect($chunks)->toBe([[1, 2, 3], [7, 8]]);

    ($off)();
    $ws->emitMessage("\x09");
    expect($chunks)->toHaveCount(2);
});

it('delivers server error events as events without throwing', function () {
    $conn = connectRealtime(['clientSecret' => 'sec', 'WebSocket' => MockRealtimeWebSocket::class]);
    $ws = MockRealtimeWebSocket::$instances[0];

    $serverErrors = [];
    $protocolErrors = [];
    $conn->on('error', function (array $event) use (&$serverErrors): void {
        $serverErrors[] = $event['error']['code'] . ':' . $event['error']['message'];
    });
    $conn->onError(function (\TiborSrc\GrokSdkPhp\APIError $err) use (&$protocolErrors): void {
        $protocolErrors[] = $err;
    });

    $ws->emitJson([
        'event_id' => 'evt_err',
        'type' => 'error',
        'error' => [
            'type' => 'invalid_request_error',
            'code' => 'invalid_audio_format',
            'message' => 'Unsupported audio format',
        ],
    ]);
    $ws->emitJson([
        'type' => 'response.done',
        'response' => ['id' => 'resp_1', 'status' => 'completed'],
    ]);
    $ws->emitClose(1000, 'done', true);

    $events = [];
    foreach ($conn as $event) {
        $events[] = $event;
    }

    expect($protocolErrors)->toHaveCount(0);
    expect($serverErrors)->toBe(['invalid_audio_format:Unsupported audio format']);
    expect(array_column($events, 'type'))->toBe(['error', 'response.done']);
});

it('surfaces malformed JSON frames and invalid payloads as APIProtocolError', function () {
    $conn = connectRealtime(['clientSecret' => 'sec', 'WebSocket' => MockRealtimeWebSocket::class]);
    $ws = MockRealtimeWebSocket::$instances[0];

    $errors = [];
    $conn->onError(function (\TiborSrc\GrokSdkPhp\APIError $err) use (&$errors): void {
        $errors[] = $err;
    });

    $ws->emitMessage('{not valid json');
    expect(fn () => iterator_to_array($conn))->toThrow(APIProtocolError::class);

    $ws->emitMessage(json_encode(['no_type' => true]));
    expect(fn () => iterator_to_array($conn))->toThrow(APIProtocolError::class);

    $ws->emitMessage(42);
    expect(fn () => iterator_to_array($conn))->toThrow(APIProtocolError::class);

    expect($errors)->toHaveCount(3);
    expect($errors[0])->toBeInstanceOf(APIProtocolError::class);
});

it('reports post-open WebSocket transport errors to onError() and iteration', function () {
    $conn = connectRealtime(['clientSecret' => 'sec', 'WebSocket' => MockRealtimeWebSocket::class]);
    $ws = MockRealtimeWebSocket::$instances[0];

    $errors = [];
    $conn->onError(function (\TiborSrc\GrokSdkPhp\APIError $err) use (&$errors): void {
        $errors[] = $err;
    });

    $ws->emitError(new Error('connection reset'));
    $ws->emitClose(1006, '', false);

    expect(fn () => iterator_to_array($conn))->toThrow(APIConnectionError::class, 'connection reset');
    expect($errors)->toHaveCount(1);
    expect($errors[0])->toBeInstanceOf(APIConnectionError::class);

    $connNoIter = connectRealtime(['clientSecret' => 'sec', 'WebSocket' => MockRealtimeWebSocket::class]);
    $wsNoIter = MockRealtimeWebSocket::$instances[1];
    $wsNoIter->emitError(new Error('dropped without iterator'));
    $wsNoIter->emitClose(1006, '', false);
    $connNoIter->waitClosed();
});

it('falls back to a non-empty message for post-open ErrorEvent with empty messages', function () {
    $conn = connectRealtime(['clientSecret' => 'sec', 'WebSocket' => MockRealtimeWebSocket::class]);
    $ws = MockRealtimeWebSocket::$instances[0];

    $errors = [];
    $conn->onError(function (\TiborSrc\GrokSdkPhp\APIError $err) use (&$errors): void {
        $errors[] = $err;
    });

    $rawError = new TypeError('');
    $ws->emitError(['type' => 'error', 'message' => '', 'error' => $rawError]);
    $ws->emitClose(1006, '', false);

    try {
        iterator_to_array($conn);
        expect(false)->toBeTrue();
    } catch (APIConnectionError $err) {
        expect(trim($err->getMessage()))->not->toBe('');
        expect($err->cause)->toBe($rawError);
    }
    expect($errors)->toHaveCount(1);
    expect(trim($errors[0]->getMessage()))->not->toBe('');
    expect($errors[0]->cause)->toBe($rawError);
});

it('drops oldest unread events when the iterator buffer is full and keeps errors', function () {
    $conn = connectRealtime([
        'clientSecret' => 'sec',
        'maxEventBufferSize' => 2,
        'WebSocket' => MockRealtimeWebSocket::class,
    ]);
    $ws = MockRealtimeWebSocket::$instances[0];

    $ws->emitJson(['type' => 'input_audio_buffer.cleared', 'event_id' => '1']);
    $ws->emitJson(['type' => 'input_audio_buffer.cleared', 'event_id' => '2']);
    $ws->emitJson(['type' => 'input_audio_buffer.cleared', 'event_id' => '3']);

    $firstPass = [];
    foreach ($conn as $event) {
        $firstPass[] = $event['event_id'] ?? null;
        break;
    }
    expect($firstPass)->toBe(['2']);
    expect($conn->isOpen)->toBeTrue();

    $remaining = [];
    foreach ($conn as $event) {
        $remaining[] = $event['event_id'] ?? null;
        break;
    }
    expect($remaining)->toBe(['3']);

    $ws->emitMessage('{malformed');
    $ws->emitJson(['type' => 'input_audio_buffer.cleared', 'event_id' => 'evict-1']);
    $ws->emitJson(['type' => 'input_audio_buffer.cleared', 'event_id' => 'evict-2']);
    $ws->emitJson(['type' => 'input_audio_buffer.cleared', 'event_id' => 'evict-3']);

    expect(fn () => iterator_to_array($conn))->toThrow(APIProtocolError::class);
});

it('rejects a second iterator while one is active', function () {
    $conn = connectRealtime(['clientSecret' => 'sec', 'WebSocket' => MockRealtimeWebSocket::class]);
    $it = $conn->getIterator();
    expect(fn () => $conn->getIterator())->toThrow(RuntimeException::class, 'already being iterated');
    unset($it);
});

it('delivers errors even when maxEventBufferSize is 0', function () {
    $conn = connectRealtime([
        'clientSecret' => 'sec',
        'maxEventBufferSize' => 0,
        'WebSocket' => MockRealtimeWebSocket::class,
    ]);
    $ws = MockRealtimeWebSocket::$instances[0];

    $ws->emitJson(['type' => 'input_audio_buffer.cleared', 'event_id' => 'dropped-event']);
    $ws->emitMessage('{bad json');
    $ws->emitClose(1000, 'done', true);

    expect(fn () => iterator_to_array($conn))->toThrow(APIProtocolError::class);
});

it('handles a pre-closed WebSocket in new RealtimeConnection() immediately', function () {
    $ws = new MockRealtimeWebSocket('wss://api.grok.com/v1/realtime');
    $ws->readyState = 3;
    $conn = new RealtimeConnection($ws, ['url' => $ws->url]);
    expect($conn->isOpen)->toBeFalse();
    expect($conn->readyState)->toBe(3);
    expect($conn->waitClosed())->toBe(['code' => 1005, 'reason' => '', 'wasClean' => false]);
    expect($ws->listeners)->toBe([]);

    $events = [];
    foreach ($conn as $event) {
        $events[] = $event;
    }
    expect($events)->toBe([]);
});

it('supports maxEventBufferSize 0 and close() argument variants', function () {
    $conn = connectRealtime([
        'clientSecret' => 'sec',
        'maxEventBufferSize' => 0,
        'WebSocket' => MockRealtimeWebSocket::class,
    ]);
    $ws = MockRealtimeWebSocket::$instances[0];

    $ws->emitJson(['type' => 'input_audio_buffer.cleared', 'event_id' => 'dropped']);
    $conn->close(1001);
    $conn->close(1000);
    expect($conn->waitClosed())->toBe(['code' => 1001, 'reason' => '', 'wasClean' => true]);

    $seen = [];
    foreach ($conn as $event) {
        $seen[] = $event;
    }
    expect($seen)->toBe([]);
});

it('handles read-only binaryType and synchronous open mocks', function () {
    MockRealtimeWebSocket::$readonlyBinaryType = true;
    MockRealtimeWebSocket::$syncOpen = true;
    $conn = connectRealtime(['clientSecret' => 'sec', 'WebSocket' => MockRealtimeWebSocket::class]);
    expect($conn->isOpen)->toBeTrue();
    $conn->close();
    $conn->waitClosed();
});

it('rejects immediately when AbortSignal is already aborted', function () {
    $ac = new AbortController();
    $ac->abort('cancelled up front');
    expect(fn () => connectRealtime([
        'clientSecret' => 'sec',
        'signal' => $ac->signal,
        'WebSocket' => MockRealtimeWebSocket::class,
    ]))->toThrow(AbortError::class);
    expect(MockRealtimeWebSocket::$instances)->toHaveCount(0);
});

it('closes the socket and rejects with AbortError when aborted mid-handshake', function () {
    MockRealtimeWebSocket::$autoOpen = false;
    $ac = new AbortController();
    MockRealtimeWebSocket::$onFlush = static function () use ($ac): void {
        $ac->abort('cancelled mid-handshake');
    };
    expect(fn () => connectRealtime([
        'clientSecret' => 'sec',
        'signal' => $ac->signal,
        'WebSocket' => MockRealtimeWebSocket::class,
    ]))->toThrow(AbortError::class);
    expect(MockRealtimeWebSocket::$instances[0]->closeCalls)->not->toBeEmpty();
});

it('closes the socket and rejects with TimeoutError when connect times out', function () {
    MockRealtimeWebSocket::$autoOpen = false;
    expect(fn () => connectRealtime([
        'clientSecret' => 'sec',
        'timeout' => 20,
        'WebSocket' => MockRealtimeWebSocket::class,
    ]))->toThrow(TimeoutError::class);
    expect(MockRealtimeWebSocket::$instances[0]->closeCalls)->not->toBeEmpty();
});

it('rejects with APIConnectionError when WebSocket errors before open', function () {
    MockRealtimeWebSocket::$autoOpen = false;
    MockRealtimeWebSocket::$pendingConnectEvent = ['error', new Error('Unexpected server response: 401')];
    expect(fn () => connectRealtime([
        'clientSecret' => 'sec',
        'WebSocket' => MockRealtimeWebSocket::class,
    ]))->toThrow(APIConnectionError::class, '401');
});

it('falls back to a descriptive handshake error that does not echo secrets', function () {
    MockRealtimeWebSocket::$autoOpen = false;
    $secret = 'xai-ephemeral-secret-do-not-leak';
    MockRealtimeWebSocket::$pendingConnectEvent = ['error', ['type' => 'error', 'message' => '', 'error' => new TypeError('')]];
    try {
        connectRealtime([
            'clientSecret' => $secret,
            'model' => 'grok-voice-latest',
            'WebSocket' => MockRealtimeWebSocket::class,
        ]);
        expect(false)->toBeTrue();
    } catch (APIConnectionError $err) {
        expect(trim($err->getMessage()))->not->toBe('');
        expect($err->getMessage())->toMatch('/API key|client secret/i');
        expect($err->getMessage())->toMatch('/model/i');
        expect($err->getMessage())->toMatch('/network/i');
        expect($err->getMessage())->not->toContain($secret);
    }

    $apiKey = 'xai-server-key-do-not-leak';
    $client = new Grok([
        'apiKey' => $apiKey,
        'maxRetries' => 0,
        'fetch' => fn () => jsonResponse([]),
    ]);
    MockRealtimeWebSocket::$autoOpen = false;
    MockRealtimeWebSocket::$pendingConnectEvent = ['error', ['type' => 'error', 'message' => '', 'error' => new TypeError('')]];
    try {
        $client->voice->realtime->connect([
            'model' => 'grok-voice-latest',
            'WebSocket' => MockRealtimeWebSocket::class,
        ]);
        expect(false)->toBeTrue();
    } catch (APIConnectionError $err) {
        expect($err->getMessage())->not->toContain($apiKey);
        expect($err->clientRequestId)->toMatch('/^[0-9a-f-]{36}$/i');
    }
});

it('rejects with APIConnectionError when WebSocket closes before open', function () {
    MockRealtimeWebSocket::$autoOpen = false;
    MockRealtimeWebSocket::$pendingConnectEvent = ['close', ['code' => 1006, 'reason' => 'handshake rejected', 'wasClean' => false]];
    expect(fn () => connectRealtime([
        'clientSecret' => 'sec',
        'WebSocket' => MockRealtimeWebSocket::class,
    ]))->toThrow(APIConnectionError::class, '1006');
});

it('wraps synchronous WebSocket constructor failures as APIConnectionError', function () {
    MockRealtimeWebSocket::$throwOnConstruct = new Error('bad constructor call');
    expect(fn () => connectRealtime([
        'clientSecret' => 'sec',
        'WebSocket' => MockRealtimeWebSocket::class,
    ]))->toThrow(APIConnectionError::class);
});

it('populates clientRequestId on server connect abort and constructor errors', function () {
    $client = new Grok([
        'apiKey' => 'server-api-key',
        'maxRetries' => 0,
        'fetch' => fn () => jsonResponse([]),
    ]);

    $preAborted = new AbortController();
    $preAborted->abort('cancelled before connect');
    try {
        $client->voice->realtime->connect([
            'signal' => $preAborted->signal,
            'WebSocket' => MockRealtimeWebSocket::class,
        ]);
        expect(false)->toBeTrue();
    } catch (AbortError $err) {
        expect($err->requestId)->toBeNull();
        expect($err->clientRequestId)->toMatch('/^[0-9a-f-]{36}$/i');
    }

    MockRealtimeWebSocket::$throwOnConstruct = new Error('ctor boom');
    try {
        $client->voice->realtime->connect(['WebSocket' => MockRealtimeWebSocket::class]);
        expect(false)->toBeTrue();
    } catch (APIConnectionError $err) {
        expect($err->requestId)->toBeNull();
        expect($err->clientRequestId)->toMatch('/^[0-9a-f-]{36}$/i');
    }
});

it('rejects immediately when WebSocket is already CLOSING or CLOSED on construct', function () {
    foreach ([2, 3] as $state) {
        MockRealtimeWebSocket::reset();
        MockRealtimeWebSocket::$initialReadyState = $state;
        expect(fn () => connectRealtime([
            'clientSecret' => 'sec',
            'WebSocket' => MockRealtimeWebSocket::class,
        ]))->toThrow(APIConnectionError::class);
    }
});

/** @return array{0: string, 1: string} base URL and request-dump path */
function serveRealtimeUpgrade(?array $firstMessage = null): array
{
    $script = tempnam(sys_get_temp_dir(), 'grok-rt-');
    $meta = tempnam(sys_get_temp_dir(), 'grok-rt-meta-');
    $messageJson = $firstMessage === null ? '' : json_encode($firstMessage, JSON_THROW_ON_ERROR);
    file_put_contents($script, <<<'PHP'
<?php
$server = stream_socket_server('tcp://127.0.0.1:0');
fwrite(STDOUT, stream_socket_get_name($server, false) . "\n");
fflush(STDOUT);
$conn = stream_socket_accept($server, 5);
$buf = '';
while (! str_contains($buf, "\r\n\r\n")) {
    $chunk = fread($conn, 8192);
    if ($chunk === false || $chunk === '') {
        break;
    }
    $buf .= $chunk;
}
file_put_contents($argv[1], $buf);
if (! preg_match('/Sec-WebSocket-Key:\s*(\S+)/i', $buf, $match)) {
    fwrite($conn, "HTTP/1.1 400 Bad Request\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
    fclose($conn);
    exit(0);
}
$accept = base64_encode(sha1($match[1] . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
$protocol = '';
if (preg_match('/Sec-WebSocket-Protocol:\s*(\S+)/i', $buf, $proto)) {
    $protocol = "Sec-WebSocket-Protocol: {$proto[1]}\r\n";
}
fwrite($conn, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: {$accept}\r\n{$protocol}\r\n");
$payload = $argv[2];
if ($payload !== '') {
    $len = strlen($payload);
    if ($len < 126) {
        fwrite($conn, chr(0x81) . chr($len) . $payload);
    } else {
        fwrite($conn, chr(0x81) . chr(126) . pack('n', $len) . $payload);
    }
}
fwrite($conn, chr(0x88) . chr(0x02) . chr(0x03) . chr(0xe8));
fclose($conn);
PHP);
    $proc = proc_open(
        [PHP_BINARY, $script, $meta, $messageJson],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    $address = trim((string) fgets($pipes[1]));
    register_shutdown_function(static function () use ($proc, $pipes, $script, $meta): void {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        if (is_resource($proc)) {
            proc_close($proc);
        }
        @unlink($meta);
        @unlink($script);
    });

    return ['http://' . $address . '/v1', $meta];
}

it('sends Authorization and custom headers using the stream WebSocket client', function () {
    [$baseURL, $meta] = serveRealtimeUpgrade([
        'event_id' => 'evt_1',
        'type' => 'session.created',
        'session' => ['id' => 'sess_1', 'type' => 'realtime', 'object' => 'realtime.session', 'model' => 'grok-voice-latest'],
    ]);

    $client = new Grok([
        'apiKey' => 'native-php-key',
        'baseURL' => $baseURL,
        'defaultHeaders' => ['x-custom-default' => 'ok'],
        'maxRetries' => 0,
        'timeout' => 5000,
        'fetch' => fn () => jsonResponse([]),
    ]);
    $conn = $client->voice->realtime->connect([
        'model' => 'grok-voice-latest',
        'reasoning' => ['effort' => 'none'],
        'timeout' => 5000,
    ]);

    $events = [];
    foreach ($conn as $event) {
        $events[] = $event;
    }
    $closed = $conn->waitClosed();
    $seen = is_file($meta) ? (string) file_get_contents($meta) : '';

    expect($seen)->toContain('GET /v1/realtime?model=grok-voice-latest&reasoning.effort=none HTTP/1.1');
    expect(strtolower($seen))->toContain('authorization: bearer native-php-key');
    expect(strtolower($seen))->toContain('x-custom-default: ok');
    expect($seen)->toMatch('/x-client-request-id: [0-9a-f-]{36}/i');
    expect($events)->toHaveCount(1);
    expect($events[0]['type'])->toBe('session.created');
    expect($closed['code'])->toBe(1000);
});

it('sends xai-client-secret subprotocol using the stream WebSocket client', function () {
    [$baseURL, $meta] = serveRealtimeUpgrade();

    $conn = connectRealtime([
        'clientSecret' => 'ephemeral-tok',
        'baseURL' => $baseURL,
        'model' => 'grok-voice-latest',
        'timeout' => 5000,
    ]);
    $conn->waitClosed();
    $seen = is_file($meta) ? (string) file_get_contents($meta) : '';

    expect($seen)->toContain('Sec-WebSocket-Protocol: xai-client-secret.ephemeral-tok');
    expect($seen)->not->toContain('Authorization:');
});

it('rejects with a non-empty APIConnectionError when the server rejects upgrade with HTTP 400', function () {
    $script = tempnam(sys_get_temp_dir(), 'grok-rt-bad-');
    file_put_contents($script, <<<'PHP'
<?php
$server = stream_socket_server('tcp://127.0.0.1:0');
fwrite(STDOUT, stream_socket_get_name($server, false) . "\n");
fflush(STDOUT);
$conn = stream_socket_accept($server, 5);
$buf = '';
while (! str_contains($buf, "\r\n\r\n")) {
    $chunk = fread($conn, 8192);
    if ($chunk === false || $chunk === '') {
        break;
    }
    $buf .= $chunk;
}
fwrite($conn, "HTTP/1.1 400 Bad Request\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
fclose($conn);
PHP);
    $proc = proc_open(
        [PHP_BINARY, $script],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    $address = trim((string) fgets($pipes[1]));
    register_shutdown_function(static function () use ($proc, $pipes, $script): void {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        if (is_resource($proc)) {
            proc_close($proc);
        }
        @unlink($script);
    });

    $secret = 'invalid-ephemeral-tok';
    try {
        connectRealtime([
            'clientSecret' => $secret,
            'baseURL' => 'http://' . $address . '/v1',
            'model' => 'grok-voice-latest',
            'timeout' => 5000,
        ]);
        expect(false)->toBeTrue();
    } catch (APIConnectionError $err) {
        expect(trim($err->getMessage()))->not->toBe('');
        expect($err->getMessage())->not->toContain($secret);
    }
});
