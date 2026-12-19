# Changelog

All notable changes to this PHP port of the SpaceXSI TypeScript SDK are documented here. Version numbers follow `@grok/sdk` (also published as `@xai-official/sdk`). PHP-only subversions such as 0.2.11.1 keep that TypeScript version and add a fourth segment, as 0.2.1.1 did.

Releases of this port through 0.2.13 were published as `tibor-src/xai-sdk-php`. This package continues that line as `tibor-src/grok-sdk-php`. See [UPGRADE.md](./UPGRADE.md).

## [0.2.17] - 2026-12-19

### Changed

- **Behavior change:** The default `baseURL` is now `https://api.grok.com/v1`, so a client without `baseURL` sends requests to `api.grok.com`, and the realtime WebSocket connects to `wss://api.grok.com/v1/realtime`. `https://api.x.ai/v1` keeps working. If a firewall allowlist, proxy, or test mock names `api.x.ai`, add `api.grok.com` or pass `baseURL` `https://api.x.ai/v1`.
- Documentation links now point to `docs.grok.com`. The README streaming STT URL is `wss://api.grok.com/v1/stt`.
- `SDK_VERSION` is `0.2.17`, matching `@grok/sdk` 0.2.17. `SDK_USER_AGENT` is `grok-sdk/0.2.17 (php)`. The `xai-sdk-version` request header is `php/0.2.17`.

The TypeScript release also parses the updated voice docs table in `generate:voice` (PR #75), points generator source comments at `docs.grok.com` / `api.grok.com`, and bumps `package.json` / `src/version.ts`. Those generator scripts and npm versioning do not apply here. Composer versions this package from git tags (`composer.json` has no `version` field). PHP `SDK_VERSION` lives in `src/functions.php`. Pest covers the default base URL and that an explicit `https://api.x.ai/v1` still works.

## [0.2.16] - 2026-12-18

### Added

- SIP-only Realtime server events `output_audio_buffer.started`, `output_audio_buffer.stopped`, and `output_audio_buffer.cleared` on `KNOWN_REALTIME_SERVER_EVENT_TYPES`, `isKnownRealtimeServerEventType()`, and `RealtimeConnection::on()`. Each event has `response_id` and optional `event_id`. Direct WebSocket connections do not send them. PHP has no `RealtimeOutputAudioBuffer*Event` types; events are associative arrays.

### Changed

- Compacted conversation items (`responses->compact()` `output` entries) have `type` `"compaction"`, matching `CompactionOutputItem.type` in `@grok/sdk`. PHP has no `CompactionOutputItem` type; the field is a string on the output array. Passing `$compacted->output` back unchanged still works. Building an item yourself should set `type` to `"compaction"`.
- `SDK_VERSION` is `0.2.16`, matching `@grok/sdk` 0.2.16. `SDK_USER_AGENT` is `grok-sdk/0.2.16 (php)`. The `xai-sdk-version` request header is `php/0.2.16`.

The TypeScript release also stops publishing the `@xai-official/sdk` npm mirror (last version 0.2.14), overrides vite to 7.3.8 and updates semver for security advisories, regenerates OpenAPI types (including an unused `InputAudio` schema), and adds TypeScript compile fixtures. Those npm/CI/OpenAPI-generator changes do not apply here. Composer versions this package from git tags (`composer.json` has no `version` field). PHP `SDK_VERSION` lives in `src/functions.php`. Pest covers the SIP buffer events and compaction `type` `"compaction"`.

## [0.2.15] - 2026-12-18

### Added

- Realtime `session.update` audio format arrays accept `ptime_ms` (`10` or `20`) on `audio/opus` output, matching `RealtimeAudioFormat.ptime_ms` in `@grok/sdk`. It sets the output packet duration in milliseconds. The server default is `10`. PHP has no `RealtimeAudioFormat` type; the field is sent as part of the session payload array.

### Fixed

- Calling an unsubscribe function returned by `RealtimeConnection::on()` a second time no longer removes listeners that were added for the same event type after the first call. Each subscription owns a slot, so a repeated unsubscribe is a no-op even when a later listener is the same callable. The same slot identity applies to `onAudio()` and `onError()`.

### Changed

- `SDK_VERSION` is `0.2.15`, matching `@grok/sdk` 0.2.15. `SDK_USER_AGENT` is `grok-sdk/0.2.15 (php)`. The `xai-sdk-version` request header is `php/0.2.15`.

The TypeScript release also bumps `package.json` / `src/version.ts` and the `realtime.compile.ts` fixture that types `ptime_ms: 20` on opus output. `package.json` versioning does not apply here (Composer versions this package from git tags). `realtime.compile.ts` is TypeScript-only; Pest covers the same payload and the repeated-unsubscribe behaviour.

## [0.2.14] - 2026-12-11

### Added

- Realtime voice (Speech to Speech) WebSocket client: `$client->voice->realtime->connect()` for server-side API key authentication via the `Authorization` header, and standalone `connectRealtime(['clientSecret' => $secret])` for ephemeral-token authentication via the `xai-client-secret.<token>` subprotocol. PHP uses a stream-based RFC 6455 client by default (no Node `WebSocket` global); pass a `WebSocket` option to inject another implementation.
- `RealtimeConnection` with `send()`, binary `sendAudio()` and `onAudio()`, typed `on()` / `on('*')` listeners returning unsubscribe functions, `onError()` for protocol and transport errors, bounded `foreach` iteration, `close()`, and `waitClosed()`.
- `KNOWN_REALTIME_SERVER_EVENT_TYPES` and `isKnownRealtimeServerEventType()` for all documented Realtime server events, including `"ping"` keepalive events.
- SIP call control helpers `$client->voice->calls->hangup()` (`POST /v1/realtime/calls/{call_id}/hangup`) and `$client->voice->calls->refer()` (`POST /v1/realtime/calls/{call_id}/refer`).
- Additional optional live session fields used by the TypeScript types (`audio` transport, VAD parameters, `response_id` / `audio_duration_ms` on audio deltas) are accepted as arrays on events and `session.update` payloads. Descriptive fallback `APIConnectionError` messages when a WebSocket handshake or transport error event has an empty message.

### Changed

- `SDK_VERSION` is `0.2.14`, matching `@grok/sdk` 0.2.14. `SDK_USER_AGENT` is `grok-sdk/0.2.14 (php)`. The `xai-sdk-version` request header is `php/0.2.14`.

The TypeScript release also overrides `minimatch` to 11.0.10 (`package.json`, `pnpm-lock.yaml`, `pnpm-workspace.yaml`), updates `scripts/test-package.mjs` and `vitest.config.ts`, and adds `.gitleaksignore`. Those are JavaScript tooling and do not apply here. `realtime.compile.ts` is TypeScript-only compile checks; PHP covers the same event-type registry in Pest tests. PHP has no browser or Worker runtime, so the TypeScript guard that refuses `$client->voice->realtime->connect()` in browsers is not ported; `connectRealtime()` still refuses an `apiKey`. PHP `Blob` audio frames are already buffered bytes, so the TypeScript async Blob ordering chain is not needed.

## [0.2.13] - 2026-12-02

First release of `tibor-src/grok-sdk-php`. API behavior matches `tibor-src/xai-sdk-php` v0.2.13 and `@grok/sdk` 0.2.13.

### Changed

- Composer package is `tibor-src/grok-sdk-php`. Namespace is `TiborSrc\GrokSdkPhp`.
- Primary client class is `Grok`. `SpaceXSI` and `SpaceXAI` aliases are not defined.
- `SDK_VERSION` is `0.2.13`. `SDK_USER_AGENT` is `grok-sdk/0.2.13 (php)`. The `xai-sdk-version` request header is still `php/0.2.13`.
- Missing-key and credential errors start with `Grok:`.

The TypeScript release also makes `@grok/sdk` the main npm package name and keeps `@xai-official/sdk` as a mirror with the same build and version (`package.json`, `scripts/prepare.mjs`, `scripts/rename-artifact.mjs`). This port has one Composer package, so those publish scripts do not apply here.

## [0.2.12] - 2026-11-30

### Added

- `Grok` is a new named alias of the `SpaceXSI` client class, so `new Grok()`, `instanceof Grok`, and a `Grok` type hint all work. It is not deprecated.
- The client reads the API key from `GROK_API_KEY` when `XAI_API_KEY` is not set or is empty. `XAI_API_KEY` is used when both are set, and the `apiKey` option still overrides both. The error for a missing key names both variables.

### Changed

- `SDK_VERSION` is `0.2.12`, matching `@xai-official/sdk` 0.2.12. The `user-agent` and `xai-sdk-version` request headers follow that version.

The TypeScript release also adds ESM/CJS package smoke for the `Grok` export (`scripts/test-package.mjs`). PHP loads one Composer autoload; `class_alias` covers `Grok` the same way as `SpaceXAI`. That smoke script does not apply here.

## [0.2.11.1] - 2026-11-26

### Changed

- `SDK_VERSION` is `0.2.11.1`. The port still matches `@xai-official/sdk` 0.2.11. Packagist locked published 0.2.11 to an earlier commit, so this subversion is the installable 0.2.11 port (`composer require tibor-src/xai-sdk-php:0.2.11.1`). The `user-agent` and `xai-sdk-version` request headers follow `0.2.11.1`.

## [0.2.11] - 2026-11-25

### Added

- `voice->transcribe()` takes `redact` and `show_redacted_text`. `redact` is a list of groups (`pii`, `pci`, `phi`) or single types such as `ssn`, each sent as its own `redact` field, and the API replaces matching values in `text`, `words`, and `channels` with tags such as `[NAME_1]`. With `show_redacted_text` set to `true`, each redacted word has the original words in `redacted_text`. `KNOWN_TRANSCRIPTION_REDACTIONS` lists the groups this release names.

### Changed

- Removed the retired `grok-build-0.1` id from `KNOWN_MODEL_IDS`. It reached end of life on November 19, 2026, and the public models catalog no longer lists it. Any other string is still accepted as a model id, so existing calls run as before. The API no longer serves this model, so requests that name it will fail at runtime either way.
- `SDK_VERSION` is `0.2.11`, matching `@xai-official/sdk` 0.2.11. The `user-agent` and `xai-sdk-version` request headers follow that version.

### Fixed

- Resource methods that take an id (`files`, `batches`, `models`, `responses`, `videos`, and `voice`) throw a `TypeError` for an empty id, `"."`, or `".."` instead of sending the request. The URL parser resolved these as dot segments, so a call like `files->delete('..')` was sent as `DELETE /v1/` and `files->get('')` went to `/v1/files/`. `Wire::encodePath()` also rejects a value that isn't a string or number. Resource method signatures stay `string`, so PHP already rejects an array or object before encoding. Other ids are encoded as before.
- `responses->create()` without `stream`, and `$stream->done()` on a streaming response, return the completed response when the connection fails or is held open after the terminal event (`response.completed`, `response.failed`, or `response.incomplete`). They used to throw after a connection reset or a timeout in that window, and the caller lost a response that had already completed. The stream now ends at the terminal event: later events are not delivered, and an `error` event, an abort, or a timeout after the terminal event no longer fails the call. The SDK reads the rest of the body for up to 250 milliseconds so the connection can be reused.

The TypeScript release also stops request timeout and idle timers from keeping a Node.js process alive on their own (`unref()`). PHP has no event loop, and curl timeouts do not keep a CLI process running after a request fails, so that change does not apply here.

## [0.2.10] - 2026-11-20

### Changed

- `SDK_VERSION` is `0.2.10`, matching `@xai-official/sdk` 0.2.10. The `user-agent` and `xai-sdk-version` request headers follow that version.

The TypeScript release also publishes the same build to npm as `@grok/sdk` (release workflow, artifact rename, and package smoke under both names) and rewords the Node.js version error so it no longer names `@xai-official/sdk`. This port has one Composer package, `tibor-src/xai-sdk-php`, and no runtime PHP version error that names the package. Composer enforces `php: >=8.2` before the library loads. Those changes do not apply here.

## [0.2.9] - 2026-11-17

### Changed

- Removed the retired `grok-imagine-image-quality` id from `KNOWN_IMAGE_MODEL_IDS`. The public models catalog no longer lists it after its November 2, 2026 retirement. Any other string is still accepted as an image model id, so existing calls run as before. Use `grok-imagine-image-2.0` for new work.

### Fixed

- Streaming over SSE keeps the fields of one event together when the server ends lines with `\r\n`. A single `\r\n` was read as a blank line, so `event:` was split from its `data:` (the event name was dropped from `type`) and a `data:` value spread over several lines was parsed line by line as unknown events. Bare `\r` and `\n` line endings are unchanged.

## [0.2.8] - 2026-11-03

### Added

- `$response->watermarked` and `$stream->watermarked` tell you whether the API watermarked the text output of `responses->create()`. Each is `true` when the response has the header `x-watermark: true`, and `false` when the header is missing or has any other value. `$stream->watermarked` is available as soon as `create()` returns, and with `retryBeforeOutput`, both use the headers of the attempt that produced the response. Watermarking is on by default for supported models from November 7, 2026.

## [0.2.7] - 2026-10-29

### Added

- `voice->transcribe()` takes `webm`, `avi`, and `mov` for `audio_format`. A `Blob` without a name is sent as `audio.avi` or `audio.mov` when its MIME type is `video/x-msvideo`, `video/avi`, `video/vnd.avi`, or `video/quicktime`, or when it has no MIME type and its first bytes show AVI or QuickTime. QuickTime files were sent as `audio.mp4` before, which the API also reads.
- `guidelines` on `responses->create()` takes the `cyber` category and the `allow` behavior. The API accepts `allow` only with `cyber`, and `decline` only with `nsfw`, `violence`, and `profanity`, and rejects other pairs with `400`. `cyber` must be enabled for the API key, and the API answers `403` when it isn't.
- `incomplete_details.reason` can be `content_filter`.

### Changed

- Updated the documented API behavior to the current spec. The spec also adds an `ImageBackground` schema that no endpoint uses yet, so it changes no request or response.

## [0.2.6] - 2026-10-28

### Changed

- **Behavior change:** `timeout`, `idleTimeout`, and the `timeout` and `interval` of `videos->wait()` and `batches->wait()` are capped at 24 hours, so none of them waits without a limit. A longer value means 24 hours, and so does a `timeout` or `idleTimeout` of `0` or less, which used to mean no limit. A `wait()` timeout of `0` or less still expires at once, and an `interval` of `0` or less still polls again without a pause. A `wait()` that times out throws `TimeoutError`, so call it again to wait longer.
- Renamed the client class from `SpaceXAI` to `SpaceXSI`. `SpaceXAI` is still available as a deprecated alias of the same class, so `new SpaceXAI()`, `instanceof SpaceXAI`, and a `SpaceXAI` type hint keep working. Replace `SpaceXAI` with `SpaceXSI`.
- Client error messages start with `SpaceXSI:` instead of `SpaceXAI:`.
- The README, package description, and doc comments say SpaceXSI.

### Fixed

- With `retryBeforeOutput`, a streamed `responses->create()` whose connection drops after the `200` headers but before the first byte of the event stream is retried, like a connection that fails before the headers. It used to throw `APIConnectionError` after one request, while a drop after the first byte was retried. An idle or per-attempt timeout, or a caller abort, before the first byte still fails the call, and the default without `retryBeforeOutput` is unchanged.
- `INF`, or a value of more than about 24.8 days, no longer makes `timeout`, `idleTimeout`, or a `wait()` timeout expire at once, or a `wait()` interval poll on the next tick. These values now mean 24 hours. `NAN` counts as `0` for all of these options, so a `timeout` of `NAN` now means 24 hours instead of timing out at once.

## [0.2.5] - 2026-10-23

### Changed

- **Breaking:** `guidelines` on `responses->create()` takes the API's new categories. `category` is `nsfw`, `violence`, or `profanity`, and `behavior` is `decline`, the only behavior at this release. `sexual` is renamed to `nsfw`, and the `self_harm` and `illicit` categories and the `offer_support` behavior are removed. The API rejects the old values with `422`, so replace `sexual` with `nsfw` and remove guidelines that use `self_harm`, `illicit`, or `offer_support`. `0.2.7` adds `cyber` and `allow` on top of this set.
- Updated the documented API behavior to the current spec. A request whose `guidelines` can't be applied, such as one to a multi-agent model or one that sets `stop`, fails with `400`. `temperature` above 1 is sampled at 1, and `top_p` above the model's default, 0.95 for Grok models, is sampled at that default. The documented `top_p` default is now 0.95, and a response's `temperature` and `top_p` are the values the request sent, or the model's defaults when it omitted them. The SDK still sends the values you set. Uploads to Azure Blob SAS URLs in image `output.upload_urls` and video `output.upload_url` also send `x-ms-blob-type: BlockBlob`, and video uploads send `Content-Type: video/mp4`.
- The spec now allows up to 20 handles in `allowed_x_handles` and `excluded_x_handles` for the `x_search` tool, up from 10, and the `xSearch()` doc comment gives the limit.

## [0.2.4] - 2026-10-17

### Added

- `aspect_ratio` for `videos->generate()` accepts `21:9` and `5:2`.
- `KNOWN_REALTIME_MODEL_IDS` includes `grok-voice-3.0` and `grok-voice-2.0`. `grok-voice-latest` points to `grok-voice-3.0`. `grok-voice-think-fast-2.0` is still accepted; a session that asks for it reports `grok-voice-2.0`.
- `guidelines` on `responses->create()`: per-category instructions for model output. Each entry is `['type' => 'policy', 'category' => ..., 'behavior' => ...]`, where `category` is `sexual`, `violence`, `self_harm`, `illicit`, or `profanity` and `behavior` is `decline` (any category) or `offer_support` (`self_harm` only). Each category may appear at most once.

### Changed

- Live search has been removed. `search_parameters` on a Responses request fails with HTTP 410. A tool with `type` `live_search` is rejected. `web_search_options` is the chat-completions form of the same removal. Use `webSearch()` and `xSearch()`.
- The API accepts up to 1000 tools on a request.

## [0.2.3] - 2026-10-08

### Added

- `output.upload_urls` on image requests uploads each image to a signed URL that you provide.
- `service_tier` `fast`, which is interchangeable with `priority` and uses a model's fast deployment where it has one.
- `grok-imagine-video-1.5-lite` in `KNOWN_VIDEO_MODEL_IDS`.
- `last_frame` for `videos->generate()`, the image the video ends on. It takes the same inputs as `image`.
- `reference_audios` for `videos->generate()`. Each entry is a preset voice as `['voice_id' => ...]`, a clip as `['url' => ...]`, or a `Blob` or `File`, which the SDK converts to a data URL like `reference_images`.
- `grok-4.20-multi-agent` in `KNOWN_MODEL_IDS`, alongside `grok-4.20-multi-agent-0309`.

### Fixed

- Streams no longer fail with `SSE event exceeds 1048576 characters` when one event is larger than 1 MiB, such as the encrypted reasoning that `grok-4.20-multi-agent` sends for all its agents in one event when `store` is false. Each event now gets the same limit as a JSON response, `maxResponseBodyBytes`.
- `voice->transcribe()` names a `Blob` without a file name after its audio format, such as `audio.mp3`, so the API can tell the format. The format comes from the Blob's MIME type or, when it has none, from its first bytes, which the SDK recognizes for MP3, AAC, WAV, FLAC, Ogg, Opus, M4A, MP4, Matroska, and WebM. A `File` keeps its name, an explicit `audio_format` is sent as before, and `voice->custom->create()` names its upload the same way.
- `stripInvalidSpeechTags()` no longer removes bracketed text that is not a speech tag, such as `[they]` in a quote. Bracketed text counts as a tag when it is a known tag, has a hyphen like `[new-tag]`, or resembles a known inline tag, like `[laff]` or `[laughs]`. Other bracketed words, such as `[music]`, are read aloud, and `checkSpeechText()` does not report them.
- `stripInvalidSpeechTags()` removes markup that is not a speech tag, such as `<citation id="web:23"/>`, which the API would read aloud, and keeps the text it wraps. `checkSpeechText()` reports it.
- `batches->wait()` no longer returns right after a batch is created from `input_file_id`, while the batch reports no requests because it is still loading the file. A batch without requests counts as finished only once it is cancelled or expires.
- `videos->generate()` converts a `Blob` or `File` anywhere in the request to a data URL. A Blob in `last_frame` or `reference_audios` was sent as an empty object.

### Changed

- `maxResponseBodyBytes` also limits each event in a response stream, which had a fixed limit of 1 MiB. Stream events can now be up to 32 MiB by default, and a client that sets a lower `maxResponseBodyBytes` applies it to stream events too.

## [0.2.2] - 2026-10-05

### Fixed

- A `responses->create()` without `stream` now resolves when a `retryBeforeOutput` retry returns JSON, as it does when the first attempt returns JSON, instead of throwing `Streaming response must use text/event-stream`.

## [0.2.1] - 2026-10-02

Initial public PHP port of `@xai-official/sdk` 0.2.1.
