# Upgrade from tibor-src/xai-sdk-php

`tibor-src/grok-sdk-php` is the successor to `tibor-src/xai-sdk-php`. Version numbers still follow `@grok/sdk` (`xai-org/xai-sdk-ts`). This first release is **v0.2.13**, matching `tibor-src/xai-sdk-php` v0.2.13.

The old GitHub repository and Composer package are not renamed. Install this package and switch your imports.

## Install

```bash
composer require tibor-src/grok-sdk-php
composer remove tibor-src/xai-sdk-php
```

## Mapping

| Old (`tibor-src/xai-sdk-php`) | New (`tibor-src/grok-sdk-php`) |
| --- | --- |
| Composer name `tibor-src/xai-sdk-php` | `tibor-src/grok-sdk-php` |
| Namespace `TiborSrc\XaiSdkPhp` | `TiborSrc\GrokSdkPhp` |
| `TiborSrc\XaiSdkPhp\SpaceXSI` | `TiborSrc\GrokSdkPhp\Grok` |
| `TiborSrc\XaiSdkPhp\Grok` (alias of `SpaceXSI`) | `TiborSrc\GrokSdkPhp\Grok` (the real class) |
| `TiborSrc\XaiSdkPhp\SpaceXAI` (deprecated alias) | `TiborSrc\GrokSdkPhp\Grok` |
| User-Agent `xai-sdk/0.2.13 (php)` | `grok-sdk/0.2.13 (php)` |
| Missing-key errors starting with `SpaceXSI:` | `Grok:` |

`SpaceXSI` and `SpaceXAI` class aliases are **not** defined in this package. Replace those type names with `Grok`.

## Unchanged

- `SDK_VERSION` is `0.2.13`
- Base URL is `https://api.x.ai/v1` (through v0.2.16). From **v0.2.17** the default is `https://api.grok.com/v1`; pass `baseURL` `https://api.x.ai/v1` if you need the previous host.
- `Env::apiKey()` still reads `XAI_API_KEY` first, then `GROK_API_KEY`
- `XAI_DEBUG` still prints request debug output
- Request headers `xai-sdk-version` (`php/0.2.13`) and `xai-sdk-language` (`php/{major}.{minor}`) keep those names, because the API expects them
