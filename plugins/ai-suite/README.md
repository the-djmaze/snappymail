# SnappyMail AI Suite Plugin

The SnappyMail AI Suite plugin (`ai-suite`) adds AI email summaries, streaming Q&A, and composer draft tools to SnappyMail.

## Capabilities

### Email Summaries (Single, Thread, and Batch)
- The message view shows an inline summary card above the email body. You can move the card to a side panel on desktop screens.
- The card header shows the active scope (`Summary` or `Summary of thread (N messages)`). Use the scope button to switch between them.
- **Key Takeaways** shows up to four bullets directly. If the summary contains five or more bullets, the card shows the first three and adds a **Show more** button.
- Confidence stays hidden by default. Low-confidence summaries show a **Low confidence** badge with **Regenerate** and **Summarize Full Thread** actions.
- The **Interactive Q&A** section streams answers from `./?/PluginAiQa` with Server-Sent Events (SSE) and links citations to matching text in the email body.
- **Sender Context Insights** displays prior correspondence count, recent subjects, and mail authentication headers.
- The **More** menu (`☰`) in the message list starts **AI Summarize Selected** to build a batch executive summary.

### AI Drafts (Composer)
- The `✦` toolbar button (`Alt+Shift+A`) opens an inline AI draft bar below the composer editor.
- You can start from context chips (*Accept & propose times*, *Politely decline*, *Ask for details*, *Confirm & thank*) or enter a custom prompt.
- Bidirectional refinement chips adjust an existing draft (*Polish*, *Shorten*, *Expand*, *More Formal*, *More Casual*, *Fix Grammar*).
- The draft bar includes a **Thread context** toggle, a **Suggested Subject** action (**Apply Subject**), and a **Visual Diff** preview before replacement.
- **Insert** puts clean text at your cursor position or above `div.rl-signature` and quoted reply headers. **Replace** overwrites only the editable body above signatures and quotes.
- An undo/redo stack reverts draft insertions, and a send lock stops `Ctrl+Enter` / `Cmd+Enter` submission during generation.
- The **Reply with AI** button on a summary card opens the composer with the message context preloaded.

### Multi-Provider Configuration (`Settings → AI`)
- Supports **OpenAI**, **Anthropic (Claude)**, **Google Gemini**, **Mistral AI**, **Ollama** (local or self-hosted), and **Custom (OpenAI-Compatible HTTPS)** endpoints.
- Stores model, endpoint URL, and encrypted API key profiles independently for each provider (`provider_configs`), restoring them when you change **Default AI Provider**.
- Supports independent enable switches and per-feature provider or model overrides for Summaries, Drafts, and Q&A.
- Runs live connectivity checks (`Test Connection`) and shows per-account usage, latency, error, and token telemetry.

### Security, Privacy, and Data Storage
- **Credential Encryption**: `Plugins\AiSuite\Crypto` encrypts API keys at rest with `AES-256-GCM` and stores a `key_version` field for key rotation.
- **Transport Security**: `Plugins\AiSuite\HttpClient` enforces TLS 1.3 (`CURL_SSLVERSION_TLSv1_3`) and blocks private IP ranges (SSRF) on external HTTPS calls.
- **PII Scrubbing**: `Plugins\AiSuite\Sanitizer` replaces names, email addresses, phone numbers, card numbers, IBANs, SSNs, IPs, and secrets with placeholders before transmission, then restores them in memory.
- **Prompt-Injection Defenses**: Untrusted email and draft text stays inside `<email_content>`, `<thread_context>`, and `<user_draft>` XML delimiters.
- **GDPR / CCPA Controls**: Requires explicit consent (`PluginAiConsent`), sends zero-data-retention (ZDR) headers and flags where supported, exports user telemetry (`PluginAiExportTelemetry`), and deletes keys, cache, and telemetry on request (`PluginAiPurgeData`).
- **Writable Runtime Storage**: `Plugins\AiSuite\Telemetry` persists metrics through SnappyMail `StorageProvider` (`StorageType::CONFIG`). `Cache::resolveWritableDir()` falls back outside `plugins/ai-suite/` when the plugin directory is read-only.

## Architecture Overview

| Component | Path | Responsibility |
| --- | --- | --- |
| Plugin entrypoint | [index.php](index.php) | Registers assets, templates, admin properties, and JSON/SSE hooks. |
| Service orchestrator | [lib/AiSuiteService.php](lib/AiSuiteService.php) | Resolves runtime configuration, enforces rate limits, and runs summaries, drafts, Q&A, and data erasure. |
| Provider adapters | [lib/ProviderRegistry.php](lib/ProviderRegistry.php) | Builds provider payloads, handles reasoning token budgets, adapts HTTP `400`/`422` schemas, and parses streams. |
| HTTP client | [lib/HttpClient.php](lib/HttpClient.php) | Executes TLS 1.3 HTTPS requests, SSE streaming, SSRF validation, and HTTP `429` backoff retries. |
| Schema validator | [lib/SchemaValidator.php](lib/SchemaValidator.php) | Validates JSON summary and draft outputs and extracts fallback takeaways from prose. |
| Sanitizer | [lib/Sanitizer.php](lib/Sanitizer.php) | Extracts text from MIME parts, scrubs PII with reversible maps, and fences untrusted XML. |
| Chunker | [lib/Chunker.php](lib/Chunker.php) | Splits oversized content recursively and budgets threads in reverse-chronological order. |
| Crypto | [lib/Crypto.php](lib/Crypto.php) | Encrypts and decrypts secrets with `AES-256-GCM` and rotates key versions. |
| Cache | [lib/Cache.php](lib/Cache.php) | Stores summary payloads in SnappyMail `Cacher` and resolves writable fallback directories. |
| Telemetry | [lib/Telemetry.php](lib/Telemetry.php) | Records latency, cache hit rate, errors, tokens, and quality feedback per account. |
| Thread & sender context | [lib/ThreadAndContext.php](lib/ThreadAndContext.php) | Loads thread messages and builds sender history and mail authentication header metadata. |
| Message & composer UI | [js/ai-suite.js](js/ai-suite.js) | Binds summary cards, streaming Q&A, batch summaries, and composer draft controls. |
| Settings UI | [js/AiSuiteSettings.js](js/AiSuiteSettings.js) | Manages `Settings → AI`, per-provider profile switching, consent, and telemetry actions. |

### JSON and SSE Hooks
- **JSON actions** (`POST ./?/Json/&q[]=/0/` with `Action=Plugin<Name>`): `AiSettings`, `AiConsent`, `AiTestConnection`, `AiSummary`, `AiDraft`, `AiBatch`, `AiFeedback`, `AiPurgeData`, `AiExportTelemetry`.
- **SSE stream** (`POST ./?/PluginAiQa`): Streams Q&A text deltas and final citation metadata.

## Testing

1. Start the test container environment, or run PHP 8.1+ with the `openssl` and `curl` extensions enabled.
2. Run the plugin unit and integration test suite:

```bash
php test/ai-suite.php
```

3. Verify the JavaScript syntax with Node 22+:

```bash
node --check plugins/ai-suite/js/ai-suite.js
node --check plugins/ai-suite/js/AiSuiteSettings.js
```
