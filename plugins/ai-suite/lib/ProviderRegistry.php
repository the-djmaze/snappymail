<?php

declare(strict_types=1);

namespace Plugins\AiSuite;

/**
 * Unified AI provider adapters for OpenAI, Anthropic, Google Gemini,
 * Mistral AI, self-hosted Ollama, and custom OpenAI-compatible HTTPS endpoints.
 */
final class ProviderRegistry
{
	public const PROVIDERS = [
		'openai' => [
			'id' => 'openai',
			'label' => 'OpenAI',
			'default_model' => 'gpt-4o-mini',
			'default_context_window' => 16000,
			'endpoint' => 'https://api.openai.com/v1/chat/completions',
			'requires_key' => true,
			'zdr_supported' => true,
			'zdr_note' => 'Sends store=false and X-No-Data-Retention: true (no training on API traffic).',
		],
		'anthropic' => [
			'id' => 'anthropic',
			'label' => 'Anthropic (Claude)',
			'default_model' => 'claude-3-5-haiku-latest',
			'default_context_window' => 16000,
			'endpoint' => 'https://api.anthropic.com/v1/messages',
			'requires_key' => true,
			'zdr_supported' => true,
			'zdr_note' => 'Commercial API zero-retention policy with X-No-Data-Retention: true.',
		],
		'gemini' => [
			'id' => 'gemini',
			'label' => 'Google Gemini',
			'default_model' => 'gemini-2.5-flash',
			'default_context_window' => 16000,
			'endpoint' => 'https://generativelanguage.googleapis.com/v1beta/models/',
			'requires_key' => true,
			'zdr_supported' => true,
			'zdr_note' => 'Paid/ZDR API tier does not train on prompts; enforces X-No-Data-Retention: true.',
		],
		'mistral' => [
			'id' => 'mistral',
			'label' => 'Mistral AI',
			'default_model' => 'mistral-small-latest',
			'default_context_window' => 16000,
			'endpoint' => 'https://api.mistral.ai/v1/chat/completions',
			'requires_key' => true,
			'zdr_supported' => true,
			'zdr_note' => 'Commercial API with La Plateforme data-retention opt-out; enforces X-No-Data-Retention: true.',
		],
		'ollama' => [
			'id' => 'ollama',
			'label' => 'Ollama (Self-Hosted / Local)',
			'default_model' => 'llama3.2',
			'default_context_window' => 8192,
			'endpoint' => 'http://127.0.0.1:11434/v1/chat/completions',
			'requires_key' => false,
			'zdr_supported' => true,
			'zdr_note' => 'Runs locally on your own Ollama server; emails do not leave your infrastructure.',
		],
		'custom' => [
			'id' => 'custom',
			'label' => 'Custom (OpenAI-Compatible HTTPS)',
			'default_model' => 'gpt-4o-mini',
			'default_context_window' => 8192,
			'endpoint' => '',
			'requires_key' => true,
			'zdr_supported' => false,
			'zdr_note' => 'Requires HTTPS with TLS 1.3; verify ZDR agreement with your endpoint host.',
		],
	];

	private HttpClient $oHttp;

	public function __construct(?HttpClient $oHttp = null)
	{
		$this->oHttp = $oHttp ?? new HttpClient();
	}

	public static function listProviders(): array
	{
		return \array_values(self::PROVIDERS);
	}

	public static function normalizeProvider(string $sProvider): string
	{
		$sProvider = \strtolower(\trim($sProvider));
		return isset(self::PROVIDERS[$sProvider]) ? $sProvider : 'openai';
	}

	public static function defaultModel(string $sProvider): string
	{
		$sProvider = self::normalizeProvider($sProvider);
		return self::PROVIDERS[$sProvider]['default_model'];
	}

	private static function isOpenAiCompat(string $sProvider): bool
	{
		return \in_array($sProvider, ['openai', 'mistral', 'custom', 'ollama'], true);
	}

	private static function isReasoningOrFixedTempModel(string $sModel): bool
	{
		return 1 === \preg_match('/^(?:o\d|gpt-(?:[5-9]|\d{2,})|mistral-(?:[5-9]|\d{2,})|magistral)(?:$|[.\-])/i', \trim($sModel));
	}

	/**
	 * Executes a structured prompt (Summary or Draft schema) or free-form prompt.
	 */
	public function complete(
		array $aConfig,
		string $sSystemPrompt,
		string $sUserPrompt,
		string $sSchemaKind = 'summary', // 'summary' | 'draft' | 'none'
		int $iMaxOutputTokens = 900
	): array
	{
		$sProvider = self::normalizeProvider((string) ($aConfig['provider'] ?? 'openai'));
		$sApiKey = \trim((string) ($aConfig['api_key'] ?? ''));
		$sModel = \trim((string) ($aConfig['model'] ?? '')) ?: self::defaultModel($sProvider);
		$sCustomUrl = \trim((string) ($aConfig['custom_url'] ?? ''));
		$bEnforceZdr = (bool) ($aConfig['enforce_zdr'] ?? true);
		$bAllowLocal = 'ollama' === $sProvider || (bool) ($aConfig['allow_private_endpoints'] ?? false);

		if (self::PROVIDERS[$sProvider]['requires_key'] && '' === $sApiKey) {
			return [
				'ok' => false,
				'error_code' => 'not_configured',
				'error_message' => 'AI provider API key is not configured.',
				'recommended_fix' => 'Open Settings → AI and enter a valid API key for ' . self::PROVIDERS[$sProvider]['label'] . '.',
			];
		}

		$aRequest = $this->buildRequest(
			$sProvider,
			$sModel,
			$sApiKey,
			$sCustomUrl,
			$sSystemPrompt,
			$sUserPrompt,
			$sSchemaKind,
			$iMaxOutputTokens,
			$bEnforceZdr,
			false
		);
		if (!$aRequest['ok']) {
			return $aRequest;
		}

		$aHttpResult = $this->oHttp->postJson(
			$aRequest['url'],
			$aRequest['payload'],
			$aRequest['headers'],
			HttpClient::DEFAULT_TIMEOUT_SEC,
			$bAllowLocal
		);

		// Adapt payload on HTTP 400/422 for model-specific parameter differences (up to 2 quick adjustments)
		$aPayload = $aRequest['payload'];
		for ($iAdapt = 0; $iAdapt < 2 && empty($aHttpResult['ok']); $iAdapt++) {
			$aAdapted = self::adaptPayloadForHttp400Or422($aPayload, $aHttpResult);
			if (null === $aAdapted) {
				break;
			}
			$aPayload = $aAdapted;
			$aHttpResult = $this->oHttp->postJson(
				$aRequest['url'],
				$aPayload,
				$aRequest['headers'],
				HttpClient::DEFAULT_TIMEOUT_SEC,
				$bAllowLocal
			);
		}

		if (!$aHttpResult['ok']) {
			return $this->mapHttpFailure($sProvider, $sModel, $aHttpResult);
		}

		$aParsed = $this->parseProviderSuccess($sProvider, $aHttpResult);
		// Retry once with higher output budget if a reasoning model spent all tokens on thinking blocks
		if (!empty($aParsed['ok']) && '' === \trim((string) ($aParsed['text'] ?? '')) && self::isOpenAiCompat($sProvider)) {
			$sLimitKey = isset($aPayload['max_completion_tokens']) ? 'max_completion_tokens' : (isset($aPayload['max_tokens']) ? 'max_tokens' : '');
			if ('' !== $sLimitKey && (int) $aPayload[$sLimitKey] < 8192) {
				$aRetryPayload = $aPayload;
				$aRetryPayload[$sLimitKey] = \max(8192, (int) $aPayload[$sLimitKey] * 2);
				$aRetryHttp = $this->oHttp->postJson(
					$aRequest['url'],
					$aRetryPayload,
					$aRequest['headers'],
					HttpClient::DEFAULT_TIMEOUT_SEC,
					$bAllowLocal
				);
				if (!empty($aRetryHttp['ok'])) {
					$aRetryParsed = $this->parseProviderSuccess($sProvider, $aRetryHttp);
					$aRetryParsed['latency_ms'] = (int) ($aParsed['latency_ms'] ?? 0) + (int) ($aRetryParsed['latency_ms'] ?? 0);
					$aRetryParsed['prompt_tokens'] = (int) ($aParsed['prompt_tokens'] ?? 0) + (int) ($aRetryParsed['prompt_tokens'] ?? 0);
					$aRetryParsed['completion_tokens'] = (int) ($aParsed['completion_tokens'] ?? 0) + (int) ($aRetryParsed['completion_tokens'] ?? 0);
					$aRetryParsed['attempts'] = (int) ($aParsed['attempts'] ?? 1) + (int) ($aRetryParsed['attempts'] ?? 1);
					return $aRetryParsed;
				}
			}
		}

		return $aParsed;
	}

	/**
	 * Backward-compatible alias used by unit tests and summary caller.
	 */
	public function summarize(
		array $aConfig,
		string $sSystemPrompt,
		string $sUserPrompt,
		bool $bStructuredJson = true,
		int $iMaxOutputTokens = 900
	): array
	{
		return $this->complete(
			$aConfig,
			$sSystemPrompt,
			$sUserPrompt,
			$bStructuredJson ? 'summary' : 'none',
			$iMaxOutputTokens
		);
	}

	/**
	 * Streams token deltas via upstream SSE/NDJSON to $fnOnDelta($sDeltaText).
	 */
	public function streamChat(
		array $aConfig,
		string $sSystemPrompt,
		string $sUserPrompt,
		callable $fnOnDelta,
		int $iMaxOutputTokens = 700
	): array
	{
		$sProvider = self::normalizeProvider((string) ($aConfig['provider'] ?? 'openai'));
		$sApiKey = \trim((string) ($aConfig['api_key'] ?? ''));
		$sModel = \trim((string) ($aConfig['model'] ?? '')) ?: self::defaultModel($sProvider);
		$sCustomUrl = \trim((string) ($aConfig['custom_url'] ?? ''));
		$bEnforceZdr = (bool) ($aConfig['enforce_zdr'] ?? true);
		$bAllowLocal = 'ollama' === $sProvider || (bool) ($aConfig['allow_private_endpoints'] ?? false);

		if (self::PROVIDERS[$sProvider]['requires_key'] && '' === $sApiKey) {
			return [
				'ok' => false,
				'error_code' => 'not_configured',
				'error_message' => 'AI provider API key is not configured.',
				'recommended_fix' => 'Open Settings → AI and configure an API key or select Ollama.',
			];
		}

		$aRequest = $this->buildRequest(
			$sProvider,
			$sModel,
			$sApiKey,
			$sCustomUrl,
			$sSystemPrompt,
			$sUserPrompt,
			'none',
			$iMaxOutputTokens,
			$bEnforceZdr,
			true
		);
		if (!$aRequest['ok']) {
			return $aRequest;
		}

		$sBuffer = '';
		$sFullText = '';
		$iPromptTokens = 0;
		$iCompletionTokens = 0;
		$bGotDelta = false;

		$fnParseChunk = function (string $sChunk) use (
			$sProvider,
			&$sBuffer,
			&$sFullText,
			&$iPromptTokens,
			&$iCompletionTokens,
			&$bGotDelta,
			$fnOnDelta
		): void {
			$sBuffer .= $sChunk;
			while (false !== ($iNl = \strpos($sBuffer, "\n"))) {
				$sLine = \trim(\substr($sBuffer, 0, $iNl));
				$sBuffer = \substr($sBuffer, $iNl + 1);
				if ('' === $sLine || \str_starts_with($sLine, 'event:')) {
					continue;
				}
				if (\str_starts_with($sLine, 'data:')) {
					$sLine = \trim(\substr($sLine, 5));
				}
				if ('[DONE]' === $sLine || '' === $sLine) {
					continue;
				}
				$aDecoded = \json_decode($sLine, true);
				if (!\is_array($aDecoded)) {
					continue;
				}

				$sDelta = '';
				if (self::isOpenAiCompat($sProvider)) {
					$mRawDelta = $aDecoded['choices'][0]['delta']['content'] ?? ($aDecoded['choices'][0]['message']['content'] ?? '');
					$sDelta = self::extractOpenAiContentText($mRawDelta);
					if (isset($aDecoded['usage']['prompt_tokens'])) {
						$iPromptTokens = (int) $aDecoded['usage']['prompt_tokens'];
					}
					if (isset($aDecoded['usage']['completion_tokens'])) {
						$iCompletionTokens = (int) $aDecoded['usage']['completion_tokens'];
					}
				} elseif ('anthropic' === $sProvider) {
					if ('content_block_delta' === ($aDecoded['type'] ?? '')) {
						$sDelta = (string) ($aDecoded['delta']['text'] ?? '');
					}
					if (isset($aDecoded['message']['usage']['input_tokens'])) {
						$iPromptTokens = (int) $aDecoded['message']['usage']['input_tokens'];
					}
					if (isset($aDecoded['usage']['output_tokens'])) {
						$iCompletionTokens = (int) $aDecoded['usage']['output_tokens'];
					}
				} elseif ('gemini' === $sProvider) {
					$sDelta = (string) ($aDecoded['candidates'][0]['content']['parts'][0]['text'] ?? '');
					if (isset($aDecoded['usageMetadata']['promptTokenCount'])) {
						$iPromptTokens = (int) $aDecoded['usageMetadata']['promptTokenCount'];
					}
					if (isset($aDecoded['usageMetadata']['candidatesTokenCount'])) {
						$iCompletionTokens = (int) $aDecoded['usageMetadata']['candidatesTokenCount'];
					}
				}

				if ('' !== $sDelta) {
					$bGotDelta = true;
					$sFullText .= $sDelta;
					$fnOnDelta($sDelta);
				}
			}
		};

		$aStreamRes = $this->oHttp->postStream(
			$aRequest['url'],
			$aRequest['payload'],
			$aRequest['headers'],
			$fnParseChunk,
			25,
			$bAllowLocal
		);

		// Flush any trailing non-newline JSON payload (e.g. non-streaming mock or single response)
		if ('' !== \trim($sBuffer)) {
			$fnParseChunk("\n");
			if (!$bGotDelta && '' !== \trim($sBuffer)) {
				$aParsed = $this->parseProviderSuccess($sProvider, [
					'body' => $sBuffer,
					'latency_ms' => (int) ($aStreamRes['latency_ms'] ?? 0),
					'attempts' => 1,
					'rate_limited_retried' => false,
				]);
				if ('' !== $aParsed['text']) {
					$sFullText = $aParsed['text'];
					$iPromptTokens = $aParsed['prompt_tokens'];
					$iCompletionTokens = $aParsed['completion_tokens'];
					$fnOnDelta($sFullText);
				}
			}
		}

		if (empty($aStreamRes['ok']) && !$bGotDelta) {
			$aAdaptedStream = self::adaptPayloadForHttp400Or422($aRequest['payload'], $aStreamRes);
			if (null !== $aAdaptedStream) {
				$sBuffer = '';
				$sFullText = '';
				$aStreamRes = $this->oHttp->postStream(
					$aRequest['url'],
					$aAdaptedStream,
					$aRequest['headers'],
					$fnParseChunk,
					25,
					$bAllowLocal
				);
			}
		}

		if (empty($aStreamRes['ok'])) {
			return $this->mapHttpFailure($sProvider, $sModel, $aStreamRes);
		}

		return [
			'ok' => true,
			'text' => $sFullText,
			'prompt_tokens' => $iPromptTokens ?: Chunker::estimateTokens($sSystemPrompt . $sUserPrompt),
			'completion_tokens' => $iCompletionTokens ?: Chunker::estimateTokens($sFullText),
			'latency_ms' => (int) ($aStreamRes['latency_ms'] ?? 0),
		];
	}

	public function testConnection(array $aConfig): array
	{
		$sProvider = self::normalizeProvider((string) ($aConfig['provider'] ?? 'openai'));
		$sModel = \trim((string) ($aConfig['model'] ?? '')) ?: self::defaultModel($sProvider);

		$aResult = $this->complete(
			$aConfig,
			'You are a connectivity check. Reply with the single word OK.',
			'Ping',
			'none',
			128
		);

		if (!empty($aResult['ok'])) {
			return [
				'ok' => true,
				'provider' => $sProvider,
				'model' => $sModel,
				'latency_ms' => (int) ($aResult['latency_ms'] ?? 0),
				'tls' => 'ollama' === $sProvider ? 'Local / Configured Endpoint' : 'TLS 1.3 enforced',
				'zdr' => (bool) ($aConfig['enforce_zdr'] ?? true),
				'message' => 'Connected successfully to ' . self::PROVIDERS[$sProvider]['label'] . ' (' . $sModel . ').',
			];
		}

		return [
			'ok' => false,
			'provider' => $sProvider,
			'model' => $sModel,
			'latency_ms' => (int) ($aResult['latency_ms'] ?? 0),
			'error_code' => (string) ($aResult['error_code'] ?? 'failed'),
			'retry_after_sec' => (int) ($aResult['retry_after_sec'] ?? 0),
			'message' => (string) ($aResult['error_message'] ?? 'Connection test failed.'),
			'recommended_fix' => (string) ($aResult['recommended_fix'] ?? 'Verify your provider configuration, API key, and outbound connectivity.'),
		];
	}

	private function buildRequest(
		string $sProvider,
		string $sModel,
		#[\SensitiveParameter]
		string $sApiKey,
		string $sCustomUrl,
		string $sSystemPrompt,
		string $sUserPrompt,
		string $sSchemaKind,
		int $iMaxOutputTokens,
		bool $bEnforceZdr,
		bool $bStream
	): array
	{
		$aZdrHeaders = $bEnforceZdr ? ['X-No-Data-Retention: true'] : [];

		if (self::isOpenAiCompat($sProvider)) {
			if ('openai' === $sProvider || 'mistral' === $sProvider) {
				$sUrl = self::PROVIDERS[$sProvider]['endpoint'];
			} elseif ('ollama' === $sProvider) {
				$sUrl = '' !== $sCustomUrl
					? $this->normalizeOpenAiCompatUrl($sCustomUrl)
					: self::PROVIDERS['ollama']['endpoint'];
			} else {
				$sUrl = $this->normalizeOpenAiCompatUrl($sCustomUrl);
			}

			if ('' === $sUrl) {
				return [
					'ok' => false,
					'error_code' => 'invalid_url',
					'error_message' => 'Endpoint URL is required for ' . self::PROVIDERS[$sProvider]['label'] . '.',
					'recommended_fix' => 'Enter a valid endpoint URL in Settings → AI.',
				];
			}

			$bFixedTempModel = ('openai' === $sProvider || 'mistral' === $sProvider || 'custom' === $sProvider) && self::isReasoningOrFixedTempModel($sModel);
			$bUseMaxCompletionTokens = 'openai' === $sProvider || ('custom' === $sProvider && 1 === \preg_match('/^(?:o\d|gpt-(?:[5-9]|\d{2,}))(?:$|[.\-])/i', \trim($sModel)));

			$aBody = [
				'model' => $sModel,
				'messages' => [
					['role' => 'system', 'content' => $sSystemPrompt],
					['role' => 'user', 'content' => $sUserPrompt],
				],
			];
			if (!$bFixedTempModel) {
				$aBody['temperature'] = 'draft' === $sSchemaKind ? 0.35 : 0.1;
			}
			$iEffectiveMaxTokens = ($bFixedTempModel && 'none' !== $sSchemaKind)
				? \max($iMaxOutputTokens, 4096)
				: $iMaxOutputTokens;
			$aBody[$bUseMaxCompletionTokens ? 'max_completion_tokens' : 'max_tokens'] = $iEffectiveMaxTokens;
			if ($bStream) {
				$aBody['stream'] = true;
				if ('openai' === $sProvider) {
					$aBody['stream_options'] = ['include_usage' => true];
				}
			}
			// Mistral rejects unknown request parameters (such as OpenAI's store flag).
			if ($bEnforceZdr && ('openai' === $sProvider || 'custom' === $sProvider)) {
				$aBody['store'] = false;
			}
			if (!$bStream && ('summary' === $sSchemaKind || 'draft' === $sSchemaKind)) {
				if ('openai' === $sProvider) {
					$aBody['response_format'] = [
						'type' => 'json_schema',
						'json_schema' => [
							'name' => 'summary' === $sSchemaKind ? 'email_summary' : 'email_draft',
							'strict' => true,
							'schema' => 'summary' === $sSchemaKind ? SchemaValidator::jsonSchema() : SchemaValidator::draftJsonSchema(),
						],
					];
				} else {
					$aBody['response_format'] = ['type' => 'json_object'];
				}
			}

			$aHeaders = $aZdrHeaders;
			if ('' !== $sApiKey) {
				$aHeaders[] = 'Authorization: Bearer ' . $sApiKey;
			}

			return [
				'ok' => true,
				'url' => $sUrl,
				'payload' => $aBody,
				'headers' => $aHeaders,
			];
		}

		if ('anthropic' === $sProvider) {
			$aBody = [
				'model' => $sModel,
				'max_tokens' => $iMaxOutputTokens,
				'temperature' => 'draft' === $sSchemaKind ? 0.35 : 0.1,
				'system' => $sSystemPrompt,
				'messages' => [
					['role' => 'user', 'content' => $sUserPrompt],
				],
			];
			if ($bStream) {
				$aBody['stream'] = true;
			} elseif ('summary' === $sSchemaKind || 'draft' === $sSchemaKind) {
				$sToolName = 'summary' === $sSchemaKind ? 'emit_email_summary' : 'emit_email_draft';
				$aBody['tools'] = [[
					'name' => $sToolName,
					'description' => 'Emit structured JSON matching required schema.',
					'input_schema' => 'summary' === $sSchemaKind ? SchemaValidator::jsonSchema() : SchemaValidator::draftJsonSchema(),
				]];
				$aBody['tool_choice'] = ['type' => 'tool', 'name' => $sToolName];
			}

			return [
				'ok' => true,
				'url' => self::PROVIDERS['anthropic']['endpoint'],
				'payload' => $aBody,
				'headers' => \array_merge([
					'x-api-key: ' . $sApiKey,
					'anthropic-version: 2023-06-01',
				], $aZdrHeaders),
			];
		}

		if ('gemini' === $sProvider) {
			$sSafeModel = \preg_replace('/[^a-zA-Z0-9._\-]/', '', $sModel) ?: 'gemini-2.5-flash';
			$sMethod = $bStream ? ':streamGenerateContent?alt=sse' : ':generateContent';
			$sUrl = self::PROVIDERS['gemini']['endpoint'] . \rawurlencode($sSafeModel) . $sMethod;

			$aGenConfig = [
				'temperature' => 'draft' === $sSchemaKind ? 0.35 : 0.1,
				'maxOutputTokens' => $iMaxOutputTokens,
			];
			if (!$bStream && ('summary' === $sSchemaKind || 'draft' === $sSchemaKind)) {
				$aGenConfig['responseMimeType'] = 'application/json';
				$aGenConfig['responseSchema'] = 'summary' === $sSchemaKind
					? $this->geminiSummarySchema()
					: $this->geminiDraftSchema();
			}

			$aBody = [
				'systemInstruction' => [
					'parts' => [['text' => $sSystemPrompt]],
				],
				'contents' => [[
					'role' => 'user',
					'parts' => [['text' => $sUserPrompt]],
				]],
				'generationConfig' => $aGenConfig,
			];

			return [
				'ok' => true,
				'url' => $sUrl,
				'payload' => $aBody,
				'headers' => \array_merge([
					'x-goog-api-key: ' . $sApiKey,
				], $aZdrHeaders),
			];
		}

		return [
			'ok' => false,
			'error_code' => 'unsupported_provider',
			'error_message' => 'Unsupported AI provider: ' . $sProvider,
			'recommended_fix' => 'Choose OpenAI, Anthropic, Google Gemini, Mistral AI, Ollama, or Custom HTTPS in Settings → AI.',
		];
	}

	private function parseProviderSuccess(string $sProvider, array $aHttpResult): array
	{
		$aDecoded = \json_decode((string) ($aHttpResult['body'] ?? ''), true);
		if (!\is_array($aDecoded)) {
			return [
				'ok' => true,
				'text' => (string) ($aHttpResult['body'] ?? ''),
				'prompt_tokens' => 0,
				'completion_tokens' => 0,
				'latency_ms' => (int) ($aHttpResult['latency_ms'] ?? 0),
				'attempts' => (int) ($aHttpResult['attempts'] ?? 1),
				'rate_limited_retried' => (bool) ($aHttpResult['rate_limited_retried'] ?? false),
			];
		}

		$sText = '';
		$iPromptTokens = 0;
		$iCompletionTokens = 0;

		if (self::isOpenAiCompat($sProvider)) {
			$mRawContent = $aDecoded['choices'][0]['message']['content'] ?? ($aDecoded['message']['content'] ?? '');
			$sText = self::extractOpenAiContentText($mRawContent);
			$iPromptTokens = (int) ($aDecoded['usage']['prompt_tokens'] ?? 0);
			$iCompletionTokens = (int) ($aDecoded['usage']['completion_tokens'] ?? 0);
		} elseif ('anthropic' === $sProvider) {
			if (isset($aDecoded['content']) && \is_array($aDecoded['content'])) {
				foreach ($aDecoded['content'] as $aBlock) {
					if (\is_array($aBlock) && 'tool_use' === ($aBlock['type'] ?? '') && isset($aBlock['input'])) {
						$sText = (string) \json_encode($aBlock['input'], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
						break;
					}
					if (\is_array($aBlock) && 'text' === ($aBlock['type'] ?? '')) {
						$sText .= (string) ($aBlock['text'] ?? '');
					}
				}
			}
			$iPromptTokens = (int) ($aDecoded['usage']['input_tokens'] ?? 0);
			$iCompletionTokens = (int) ($aDecoded['usage']['output_tokens'] ?? 0);
		} elseif ('gemini' === $sProvider) {
			$sText = (string) ($aDecoded['candidates'][0]['content']['parts'][0]['text'] ?? '');
			$iPromptTokens = (int) ($aDecoded['usageMetadata']['promptTokenCount'] ?? 0);
			$iCompletionTokens = (int) ($aDecoded['usageMetadata']['candidatesTokenCount'] ?? 0);
		}

		return [
			'ok' => true,
			'text' => $sText,
			'prompt_tokens' => $iPromptTokens,
			'completion_tokens' => $iCompletionTokens,
			'latency_ms' => (int) ($aHttpResult['latency_ms'] ?? 0),
			'attempts' => (int) ($aHttpResult['attempts'] ?? 1),
			'rate_limited_retried' => (bool) ($aHttpResult['rate_limited_retried'] ?? false),
		];
	}

	private function mapHttpFailure(string $sProvider, string $sModel, array $aHttpResult): array
	{
		$sCode = (string) ($aHttpResult['error_code'] ?? 'failed');
		$iStatus = (int) ($aHttpResult['status'] ?? 0);
		$sProviderMsg = $this->extractProviderErrorMessage((string) ($aHttpResult['body'] ?? ''));

		$sFix = match ($sCode) {
			'auth_invalid' => 'Your API key was rejected or revoked. Re-enter a valid API key in Settings → AI and verify account permissions.',
			'rate_limit_429' => 'Rate limit exceeded after 3 attempts. Wait for the retry timer, switch to another model, or check your quota.',
			'timeout' => 'The request timed out. Check network latency or retry.',
			'tls_unsupported' => 'Upgrade PHP/libcurl/OpenSSL on the SnappyMail server to a build supporting TLS 1.3.',
			'tls_required' => 'Use an https:// URL for cloud/custom endpoints (or select Ollama for local http:// endpoints).',
			'ssrf_blocked' => 'The target hostname resolved to a private/local IP address and was blocked by SSRF policy.',
			default => match ($iStatus) {
				400 => 'Verify the selected model name (' . $sModel . ') and provider payload compatibility.',
				404 => 'Model "' . $sModel . '" or endpoint URL was not found. Check the model identifier or URL.',
				default => 'Verify connectivity from the SnappyMail server and retry.',
			},
		};

		return [
			'ok' => false,
			'status' => $iStatus,
			'error_code' => $sCode,
			'error_message' => '' !== $sProviderMsg ? $sProviderMsg : (string) ($aHttpResult['error_message'] ?? 'Request failed'),
			'recommended_fix' => $sFix,
			'retry_after_sec' => (int) ($aHttpResult['retry_after_sec'] ?? 0),
			'latency_ms' => (int) ($aHttpResult['latency_ms'] ?? 0),
			'attempts' => (int) ($aHttpResult['attempts'] ?? 1),
			'rate_limited_retried' => (bool) ($aHttpResult['rate_limited_retried'] ?? false),
			'provider' => $sProvider,
		];
	}

	/**
	 * Adapts an OpenAI-compatible payload after an HTTP 400/422 rejection caused by
	 * model-specific parameter restrictions (fixed temperature, max_completion_tokens, json_schema).
	 */
	private static function adaptPayloadForHttp400Or422(array $aPayload, array $aHttpResult): ?array
	{
		if (!\in_array((int) ($aHttpResult['status'] ?? 0), [400, 422], true)) {
			return null;
		}
		$sBody = \strtolower((string) ($aHttpResult['body'] ?? ''));
		$aNext = $aPayload;
		$bChanged = false;

		if (isset($aNext['temperature']) && (\str_contains($sBody, 'temperature') || \str_contains($sBody, 'reasoning_effort'))) {
			unset($aNext['temperature']);
			$bChanged = true;
		}
		if (isset($aNext['max_tokens']) && \str_contains($sBody, 'max_completion_tokens')) {
			$aNext['max_completion_tokens'] = $aNext['max_tokens'];
			unset($aNext['max_tokens']);
			$bChanged = true;
		}
		if (
			isset($aNext['response_format']['type'])
			&& 'json_schema' === $aNext['response_format']['type']
			&& ('' === $sBody || \str_contains($sBody, 'response_format') || \str_contains($sBody, 'json_schema') || \str_contains($sBody, 'schema') || !$bChanged)
		) {
			$aNext['response_format'] = ['type' => 'json_object'];
			$bChanged = true;
		}

		return $bChanged ? $aNext : null;
	}

	private static function extractOpenAiContentText(mixed $mContent): string
	{
		if (\is_string($mContent)) {
			return $mContent;
		}
		if (!\is_array($mContent)) {
			return '';
		}
		$sOut = '';
		foreach ($mContent as $mPart) {
			if (\is_string($mPart)) {
				$sOut .= $mPart;
			} elseif (\is_array($mPart)) {
				$sType = (string) ($mPart['type'] ?? 'text');
				if ('thinking' !== $sType && isset($mPart['text']) && \is_string($mPart['text'])) {
					$sOut .= $mPart['text'];
				} elseif (isset($mPart['content']) && \is_string($mPart['content']) && 'thinking' !== $sType) {
					$sOut .= $mPart['content'];
				}
			}
		}
		return $sOut;
	}

	private function extractProviderErrorMessage(string $sBody): string
	{
		if ('' === \trim($sBody)) {
			return '';
		}
		$aDecoded = \json_decode($sBody, true);
		if (\is_array($aDecoded)) {
			if (isset($aDecoded['error']['message']) && \is_string($aDecoded['error']['message'])) {
				return \substr($aDecoded['error']['message'], 0, 260);
			}
			if (isset($aDecoded['message'])) {
				if (\is_string($aDecoded['message'])) {
					return \substr($aDecoded['message'], 0, 260);
				}
				if (\is_array($aDecoded['message']) && isset($aDecoded['message']['detail'][0]['msg']) && \is_string($aDecoded['message']['detail'][0]['msg'])) {
					return \substr($aDecoded['message']['detail'][0]['msg'], 0, 260);
				}
				if (\is_array($aDecoded['message'])) {
					return \substr((string) \json_encode($aDecoded['message'], \JSON_UNESCAPED_SLASHES), 0, 260);
				}
			}
			if (isset($aDecoded['detail'][0]['msg']) && \is_string($aDecoded['detail'][0]['msg'])) {
				return \substr($aDecoded['detail'][0]['msg'], 0, 260);
			}
		}
		return \substr(\preg_replace('/\s+/', ' ', \strip_tags($sBody)) ?? '', 0, 200);
	}

	private function normalizeOpenAiCompatUrl(string $sUrl): string
	{
		$sUrl = \trim($sUrl);
		if ('' === $sUrl) {
			return '';
		}
		if (\str_ends_with($sUrl, '/v1') || \str_ends_with($sUrl, '/v1/')) {
			return \rtrim($sUrl, '/') . '/chat/completions';
		}
		return $sUrl;
	}

	private function geminiSummarySchema(): array
	{
		return [
			'type' => 'OBJECT',
			'required' => ['category', 'confidence_score', 'key_takeaways', 'action_items', 'urgency'],
			'properties' => [
				'category' => [
					'type' => 'STRING',
					'enum' => SchemaValidator::ALLOWED_CATEGORIES,
				],
				'confidence_score' => ['type' => 'NUMBER'],
				'key_takeaways' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
				'action_items' => [
					'type' => 'ARRAY',
					'items' => [
						'type' => 'OBJECT',
						'required' => ['task', 'assignee', 'due_date'],
						'properties' => [
							'task' => ['type' => 'STRING'],
							'assignee' => ['type' => 'STRING'],
							'due_date' => ['type' => 'STRING', 'nullable' => true],
						],
					],
				],
				'urgency' => [
					'type' => 'OBJECT',
					'required' => ['score', 'level', 'reason'],
					'properties' => [
						'score' => ['type' => 'INTEGER'],
						'level' => ['type' => 'STRING', 'enum' => ['low', 'medium', 'high', 'critical']],
						'reason' => ['type' => 'STRING'],
					],
				],
			],
		];
	}

	private function geminiDraftSchema(): array
	{
		return [
			'type' => 'OBJECT',
			'required' => ['subject_suggestion', 'draft_body', 'refinement_action_applied', 'language_detected'],
			'properties' => [
				'subject_suggestion' => ['type' => 'STRING'],
				'draft_body' => ['type' => 'STRING'],
				'refinement_action_applied' => ['type' => 'STRING'],
				'language_detected' => ['type' => 'STRING'],
			],
		];
	}
}
