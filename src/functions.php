<?php

declare(strict_types=1);

namespace TiborSrc\GrokSdkPhp;

const SDK_VERSION = '0.2.16';
const SDK_USER_AGENT = 'grok-sdk/' . SDK_VERSION . ' (php)';

const ENCRYPTED_REASONING = 'reasoning.encrypted_content';

/** @var list<string> */
const KNOWN_STREAM_EVENT_TYPES = [
    'ping',
    'error',
    'response.created',
    'response.in_progress',
    'response.completed',
    'response.failed',
    'response.incomplete',
    'response.output_item.added',
    'response.output_item.done',
    'response.content_part.added',
    'response.content_part.done',
    'response.output_text.delta',
    'response.output_text.done',
    'response.reasoning_text.delta',
    'response.reasoning_text.done',
    'response.reasoning_summary_text.delta',
    'response.reasoning_summary_text.done',
    'response.function_call_arguments.delta',
    'response.function_call_arguments.done',
    'response.image_generation_call.in_progress',
    'response.image_generation_call.generating',
    'response.image_generation_call.completed',
];

/** @var list<string> */
const SERVER_TOOL_CALL_TYPES = [
    'web_search_call',
    'x_search_call',
    'custom_tool_call',
    'file_search_call',
    'code_interpreter_call',
    'mcp_call',
    'tool_search_call',
    'image_generation_call',
];

/** @var list<string> */
const INLINE_SPEECH_TAGS = [
    'pause',
    'long-pause',
    'hum-tune',
    'laugh',
    'chuckle',
    'giggle',
    'cry',
    'tsk',
    'tongue-click',
    'lip-smack',
    'breath',
    'inhale',
    'exhale',
    'sigh',
];

/** @var list<string> */
const WRAPPING_SPEECH_TAGS = [
    'soft',
    'whisper',
    'loud',
    'build-intensity',
    'decrease-intensity',
    'higher-pitch',
    'lower-pitch',
    'slow',
    'fast',
    'sing-song',
    'singing',
    'emphasis',
];

/** @var list<string> */
const KNOWN_MODEL_IDS = [
    'grok-4.20',
    'grok-4.20-0309-non-reasoning',
    'grok-4.20-0309-reasoning',
    'grok-4.20-multi-agent',
    'grok-4.20-multi-agent-0309',
    'grok-4.3',
    'grok-4.5',
    'grok-4.6',
    'grok-4.7',
];

/** @var list<string> */
const KNOWN_IMAGE_MODEL_IDS = [
    'grok-imagine-image',
    'grok-imagine-image-2.0',
];

/** @var list<string> */
const KNOWN_VIDEO_MODEL_IDS = [
    'grok-imagine-video',
    'grok-imagine-video-1.5',
    'grok-imagine-video-1.5-lite',
];

/** @var list<string> */
const KNOWN_VOICE_IDS = [
    'altair', 'ara', 'atlas', 'aurora', 'carina', 'castor', 'celeste', 'cosmo',
    'eve', 'helios', 'helix', 'iris', 'kepler', 'leo', 'liora', 'lumen', 'luna',
    'lux', 'naksh', 'orion', 'perseus', 'rex', 'rigel', 'sal', 'sirius', 'ursa',
    'zagan', 'zenith',
];

/**
 * Transcription model IDs known to this release. `grok-voice-transcribe-1.0` is still accepted.
 *
 * @var list<string>
 */
const KNOWN_TRANSCRIPTION_MODEL_IDS = [
    'grok-voice-transcribe-2.0',
    'grok-voice-transcribe-1.0',
];

/**
 * Redaction groups `voice->transcribe()` `redact` accepts. Any other string is still sent, such as a
 * single type like `ssn` or `bank_account`.
 *
 * @var list<string>
 */
const KNOWN_TRANSCRIPTION_REDACTIONS = [
    'pii',
    'pci',
    'phi',
];

/**
 * Realtime voice model IDs known to this release. `grok-voice-latest` points to `grok-voice-3.0`.
 * `grok-voice-think-fast-2.0` is still accepted; a session that asks for it reports `grok-voice-2.0`.
 *
 * @var list<string>
 */
const KNOWN_REALTIME_MODEL_IDS = [
    'grok-voice-latest',
    'grok-voice-3.0',
    'grok-voice-2.0',
    'grok-voice-think-fast-2.0',
];

/** @var list<string> */
const KNOWN_REALTIME_SERVER_EVENT_TYPES = [
    'session.created',
    'conversation.created',
    'session.updated',
    'input_audio_buffer.speech_started',
    'input_audio_buffer.speech_stopped',
    'input_audio_buffer.committed',
    'input_audio_buffer.timeout_triggered',
    'input_audio_buffer.cleared',
    'conversation.item.deleted',
    'conversation.item.added',
    'conversation.item.created',
    'conversation.item.truncated',
    'conversation.item.input_audio_transcription.completed',
    'conversation.item.input_audio_transcription.updated',
    'input_audio_buffer.dtmf_event_received',
    'response.created',
    'response.output_item.added',
    'response.output_item.done',
    'response.content_part.added',
    'response.content_part.done',
    'response.output_audio_transcript.delta',
    'response.output_audio_transcript.done',
    'response.output_audio.delta',
    'response.audio.delta',
    'response.output_audio.done',
    'output_audio_buffer.started',
    'output_audio_buffer.stopped',
    'output_audio_buffer.cleared',
    'response.text.delta',
    'response.output_text.delta',
    'response.function_call_arguments.delta',
    'response.function_call_arguments.done',
    'mcp_list_tools.in_progress',
    'mcp_list_tools.completed',
    'mcp_list_tools.failed',
    'response.mcp_call_arguments.delta',
    'response.mcp_call_arguments.done',
    'response.mcp_call.in_progress',
    'response.mcp_call.completed',
    'response.mcp_call.failed',
    'response.done',
    'ping',
    'error',
];

function isKnownStreamEventType(string $type): bool
{
    return in_array($type, KNOWN_STREAM_EVENT_TYPES, true);
}

function isKnownRealtimeServerEventType(string $type): bool
{
    return in_array($type, KNOWN_REALTIME_SERVER_EVENT_TYPES, true);
}

/**
 * Builds a `wss:` or `ws:` `/realtime` URL from an HTTP(S) or WS(S) API base URL and query options.
 *
 * @param array{model?: string, call_id?: string, conversation_id?: string, reasoning?: array{effort?: string}} $query
 */
function buildRealtimeURL(string $baseURL, array $query = []): string
{
    return Realtime::buildUrl($baseURL, $query);
}

/**
 * Connect to the Grok Realtime Speech to Speech WebSocket using an ephemeral client secret.
 *
 * Authenticates via the `xai-client-secret.<value>` WebSocket subprotocol. Use
 * `$client->voice->realtime->connect()` to authenticate with an API key.
 *
 * @param array<string, mixed> $options
 */
function connectRealtime(array $options): RealtimeConnection
{
    return Realtime::connect($options);
}

function isServerToolCallType(mixed $type): bool
{
    return is_string($type) && in_array($type, SERVER_TOOL_CALL_TYPES, true);
}

/**
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function webSearch(array $options = []): array
{
    return array_merge($options, ['type' => 'web_search']);
}

/**
 * Searches posts on X. `allowed_x_handles` and `excluded_x_handles` each take up to 20 handles and can't be
 * used together. `to_date` is exclusive, so one day is `['from_date' => '2026-10-01', 'to_date' => '2026-10-02']`.
 *
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function xSearch(array $options = []): array
{
    return array_merge($options, ['type' => 'x_search']);
}

/** @return array{type: string} */
function codeExecution(): array
{
    return ['type' => 'code_interpreter'];
}

/**
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function collectionsSearch(array $options): array
{
    return array_merge($options, ['type' => 'file_search']);
}

/**
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function mcp(array $options): array
{
    return array_merge($options, ['type' => 'mcp']);
}

/**
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function imageGeneration(array $options = []): array
{
    return array_merge($options, ['type' => 'image_generation']);
}

/** @return array{type: string} */
function toolSearch(): array
{
    return ['type' => 'tool_search'];
}

/** @param array<string, mixed>|object $item */
function isMessage(mixed $item): bool
{
    return is_record($item) && ($item['type'] ?? null) === 'message';
}

function isReasoning(mixed $item): bool
{
    return is_record($item) && ($item['type'] ?? null) === 'reasoning';
}

function isFunctionCall(mixed $item): bool
{
    return is_record($item) && ($item['type'] ?? null) === 'function_call';
}

function isImageGenerationCall(mixed $item): bool
{
    return is_record($item) && ($item['type'] ?? null) === 'image_generation_call';
}

/**
 * @param list<array<string, mixed>> $output
 */
function toText(array $output): string
{
    return Porcelain::toText($output);
}

/**
 * @param list<array<string, mixed>> $output
 * @return list<array<string, mixed>>
 */
function toInput(array $output): array
{
    return Porcelain::toInput($output);
}

function parsePartialJson(string $text): mixed
{
    return PartialJson::parse($text);
}

/** @return list<string> */
function checkSpeechText(string $text): array
{
    return SpeechTags::check($text);
}

function stripInvalidSpeechTags(string $text): string
{
    return SpeechTags::stripInvalid($text);
}

/**
 * @param array<string, mixed>|list<mixed> $value
 */
function is_record(mixed $value): bool
{
    if (! is_array($value)) {
        return false;
    }

    if ($value === []) {
        return true;
    }

    return ! array_is_list($value);
}

function is_list_array(mixed $value): bool
{
    return is_array($value) && array_is_list($value);
}
