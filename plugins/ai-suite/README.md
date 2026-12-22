# SnappyMail AI Suite Plugin

Unified AI Email Summary, Interactive Streaming Q&A, and AI Email Drafts plugin for SnappyMail (`AiSuitePlugin`).

## Features

- **AI Email Drafts (Composer)**:
  - Inline AI drafting & refinement bar positioned directly below the composer text editor, toggled with a `✦` toolbar button (`Alt+Shift+A`).
  - Context-aware starter chips (e.g., *Accept & propose times*, *Politely decline*, *Ask for details*), custom instruction prompt, and bidirectional refinement chips (*Polish*, *Shorten / Expand*, *More Formal / More Casual*, *Fix Grammar*).
  - Thread Context toggle, Subject Line assistance (`Apply Subject`), automatic tone matching & language detection, intermediate preview with word-level visual diff highlighting before *Replace*, **Insert / Replace / Discard**, signature-safe smart insertion above `div.rl-signature`, Undo/Redo history stack, and composer Send lock during active generation.
  - Cross-feature **"Reply with AI"** buttons on summary cards and action items.
- **AI Email Summary (Message & Thread)**:
  - Inline collapsible top banner or responsive desktop side-panel card with explicit scope header (`Summary of this message` / `Summary of thread (N messages)`) and one-click scope switching.
  - Prioritizes **Key Takeaways** (capped at 3 concise bullets with `"Show more"` expansion) and **Action Items** (checkboxes, `.ics` export, Google Calendar, Nextcloud CalDAV, signed Task Webhook, Markdown copy, Reply with AI).
  - Subtle confidence cues (hidden raw score by default; interactive `"Low confidence"` badge with tooltip, Regenerate, Summarize Full Thread, and live HTTP 429 countdown).
  - Collapsible **Sender Context Insights** and collapsible **Interactive Q&A** powered by Server-Sent Events (`PluginAiQa`) with clickable inline citations highlighting matching snippets in the message body.
  - Multi-select **Batch Executive Summary** modal from the message list.
- **Multi-Provider Support & Unified Settings (`Settings → AI`)**:
  - Supports **OpenAI**, **Anthropic (Claude)**, **Google Gemini**, **Ollama (local/self-hosted)**, and **Custom OpenAI-compatible HTTPS** endpoints.
  - Independent feature toggles and per-feature model/provider overrides for Summaries, Drafts, and Q&A.
- **Security, Privacy & Compliance**:
  - **AES-256-GCM** JSON credential envelopes with `key_version` rotation support (`Plugins\AiSuite\Crypto`).
  - **TLS 1.3** (`CURL_SSLVERSION_TLSv1_3`) enforced on external HTTPS calls with SSRF validation (`Plugins\AiSuite\HttpClient`).
  - **PII Scrubbing & In-Memory Re-hydration (`Plugins\AiSuite\Sanitizer`)** with interactive PII badge popover and preview-only re-hydration highlights.
  - **XML Delimiter Prompt-Injection Defenses** (`<email_content>`, `<thread_context>`, `<user_draft>`).
  - **GDPR / CCPA & ZDR**: First-run consent (`PluginAiConsent`), ZDR headers/flags, Thumbs Up/Down/Report telemetry (`PluginAiFeedback`), JSON export (`PluginAiExportTelemetry`), and one-click erasure (`PluginAiPurgeData`).

## Testing

```bash
php test/ai-suite.php
```
