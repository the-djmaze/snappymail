<?php

declare(strict_types=1);

/**
 * SnappyMail AI Suite Plugin.
 *
 * Unified AI Email Summary, Interactive Streaming Q&A with inline citations,
 * AI Email Drafts & refinement with visual diffs and signature-safe insertion,
 * multi-provider routing (OpenAI, Anthropic, Gemini, Mistral, Ollama, Custom HTTPS),
 * AES-256-GCM key storage, TLS 1.3 + SSRF hardening, PII scrubbing/re-hydration,
 * and GDPR/CCPA/ZDR compliance controls.
 */

use Plugins\AiSuite\AiSuiteService;
use Plugins\AiSuite\Cache;
use Plugins\AiSuite\Crypto;
use Plugins\AiSuite\Telemetry;
use RainLoop\Enumerations\PluginPropertyType;
use RainLoop\Exceptions\ClientException;
use RainLoop\Notifications;

class AiSuitePlugin extends \RainLoop\Plugins\AbstractPlugin
{
	const
		NAME        = 'AI Suite',
		AUTHOR      = 'SnappyMail',
		URL         = 'https://snappymail.eu/',
		VERSION     = '2.1.7',
		RELEASE     = '2026-12-27',
		REQUIRED    = '2.36.0',
		CATEGORY    = 'Messages',
		LICENSE     = 'AGPL-3.0-or-later',
		DESCRIPTION = 'Unified AI Suite with inline email & thread summaries, streaming Q&A with citations, composer AI drafts & refinement, multi-provider routing, and GDPR/ZDR privacy controls.';

	private ?AiSuiteService $oService = null;

	public function __construct()
	{
		parent::__construct();
		$this->loadLibrary();
	}

	public function Supported(): string
	{
		if (!\function_exists('curl_init') || !\defined('CURL_SSLVERSION_TLSv1_3')) {
			return 'PHP cURL with TLS 1.3 (CURL_SSLVERSION_TLSv1_3) is required.';
		}
		if (!\function_exists('openssl_encrypt') || !\in_array('aes-256-gcm', \openssl_get_cipher_methods(), true)) {
			return 'PHP OpenSSL with AES-256-GCM support is required.';
		}
		return '';
	}

	public function Init(): void
	{
		$this->loadLibrary();
		$this->UseLangs(true);

		$this->addCss('css/style.css');
		$this->addJs('js/ai-suite.js');
		$this->addJs('js/AiSuiteSettings.js');

		$this->addTemplate('templates/AiSuiteSummaryPanel.html');
		$this->addTemplate('templates/AiSuiteDraftBar.html');
		$this->addTemplate('templates/PopupsAiSuiteBatch.html');
		$this->addTemplate('templates/AiSuiteSettingsTab.html');

		// Primary Section 3.2.1 & 3.3 AJAX Endpoints (Manager prepends DoPlugin -> PluginAi*)
		$this->addJsonHook('AiSummary', 'DoPluginAiSummary');
		$this->addJsonHook('AiDraft', 'DoPluginAiDraft');
		$this->addJsonHook('AiTestConnection', 'DoPluginAiTestConnection');
		$this->addJsonHook('AiSettings', 'DoPluginAiSettings');
		$this->addJsonHook('AiConsent', 'DoPluginAiConsent');
		$this->addJsonHook('AiBatch', 'DoPluginAiBatch');
		$this->addJsonHook('AiFeedback', 'DoPluginAiFeedback');
		$this->addJsonHook('AiExportWebhook', 'DoPluginAiExportWebhook');
		$this->addJsonHook('AiPurgeData', 'DoPluginAiPurgeData');
		$this->addJsonHook('AiExportTelemetry', 'DoPluginAiExportTelemetry');

		// Real-time Server-Sent Events (SSE) Q&A Streaming endpoint: ./?/PluginAiQa
		$this->addPartHook('PluginAiQa', 'DoPluginAiQaStream');

		$this->addHook('json.after-AdminPluginSettingsUpdate', 'AfterAdminSettingsUpdate');
	}

	protected function configMapping(): array
	{
		return [
			\RainLoop\Plugins\Property::NewInstance('allow_user_keys')
				->SetLabel('Allow per-user AI API keys')
				->SetType(PluginPropertyType::BOOL)
				->SetDefaultValue(true)
				->SetDescription('Allow users to configure their own AI providers, per-feature models, and AES-256-GCM encrypted API keys in Settings → AI.'),
			\RainLoop\Plugins\Property::NewInstance('default_provider')
				->SetLabel('Default AI Provider')
				->SetType(PluginPropertyType::SELECT)
				->SetOptions([
					['id' => 'openai', 'name' => 'OpenAI'],
					['id' => 'anthropic', 'name' => 'Anthropic (Claude)'],
					['id' => 'gemini', 'name' => 'Google Gemini'],
					['id' => 'mistral', 'name' => 'Mistral AI'],
					['id' => 'ollama', 'name' => 'Ollama (Self-Hosted / Local)'],
					['id' => 'custom', 'name' => 'Custom (OpenAI-Compatible HTTPS)'],
				])
				->SetDefaultValue('openai'),
			\RainLoop\Plugins\Property::NewInstance('default_model')
				->SetLabel('Default AI Model')
				->SetType(PluginPropertyType::STRING)
				->SetDefaultValue('gpt-4o-mini'),
			\RainLoop\Plugins\Property::NewInstance('default_custom_url')
				->SetLabel('Default Custom / Ollama Endpoint URL')
				->SetType(PluginPropertyType::URL)
				->SetDefaultValue(''),
			\RainLoop\Plugins\Property::NewInstance('default_api_key_enc')
				->SetLabel('Shared Fallback API Key (AES-256-GCM Encrypted)')
				->SetType(PluginPropertyType::PASSWORD)
				->SetDescription('Optional server-wide fallback API key encrypted at rest using AES-256-GCM.'),
			\RainLoop\Plugins\Property::NewInstance('enforce_zdr')
				->SetLabel('Enforce Zero-Data-Retention (ZDR)')
				->SetType(PluginPropertyType::BOOL)
				->SetDefaultValue(true)
				->SetDescription('Enforce zero-data-retention headers and non-storage flags across all external AI provider requests.'),
			\RainLoop\Plugins\Property::NewInstance('default_cache_ttl')
				->SetLabel('Default Summary Cache TTL (seconds)')
				->SetType(PluginPropertyType::INT)
				->SetDefaultValue(Cache::DEFAULT_TTL),
			\RainLoop\Plugins\Property::NewInstance('allow_private_endpoints')
				->SetLabel('Allow Private Network Endpoints')
				->SetType(PluginPropertyType::BOOL)
				->SetDefaultValue(false)
				->SetDescription('Enable only for internal/private custom gateways or task webhooks.'),
		];
	}

	public function AfterAdminSettingsUpdate(): void
	{
		$this->encryptAdminKeyIfPlaintext();
	}

	public function FilterAppDataPluginSection(bool $bAdmin, bool $bAuth, array &$aConfig): void
	{
		$this->encryptAdminKeyIfPlaintext();

		if (!$bAdmin && $bAuth) {
			try {
				$oAccount = $this->Manager()->Actions()->getAccountFromToken(false);
				if ($oAccount) {
					$aView = $this->service()->getPublicSettingsView($this, $oAccount);
					$aConfig = [
						'configured' => !empty($aView['settings']['provider_ready']),
						'consent' => !empty($aView['settings']['gdpr_consent']),
						'provider' => $aView['settings']['provider'],
						'summary_enabled' => !empty($aView['settings']['summary_enabled']),
						'draft_enabled' => !empty($aView['settings']['draft_enabled']),
						'qa_enabled' => !empty($aView['settings']['qa_enabled']),
						'has_webhook' => '' !== \trim((string) ($aView['settings']['webhook_url'] ?? '')),
					];
					return;
				}
			} catch (\Throwable $e) {
				// Fall back to empty config
			}
		}
		$aConfig = [];
	}

	private function encryptAdminKeyIfPlaintext(): void
	{
		$this->loadLibrary();
		$sRawAdminKey = \trim((string) $this->Config()->Get('plugin', 'default_api_key_enc', ''));
		if ('' !== $sRawAdminKey && !Crypto::isEncryptedEnvelope($sRawAdminKey)) {
			try {
				$oActions = $this->Manager()->Actions();
				$sMaster = Crypto::resolveMasterSecret($oActions->StorageProvider(), $oActions->Config());
				$sEnc = Crypto::encrypt($sRawAdminKey, 'admin:global', $sMaster);
				$this->Config()->Set('plugin', 'default_api_key_enc', $sEnc);
				$this->Config()->Save();
			} catch (\Throwable $e) {
				\SnappyMail\Log::warning('AiSuite', 'Could not encrypt admin key: ' . $e->getMessage());
			}
		}
	}

	public function DoPluginAiSettings(): array
	{
		$oAccount = $this->requireSessionAndCsrf();
		$sMode = \strtolower(\trim((string) $this->jsonParam('mode', '')));

		if ('get' === $sMode || (null === $this->jsonParam('provider') && null === $this->jsonParam('summary_enabled') && null === $this->jsonParam('gdpr_consent') && null === $this->jsonParam('clear_api_key') && null === $this->jsonParam('clear_webhook_secret'))) {
			return $this->jsonResponse(__FUNCTION__, $this->service()->getPublicSettingsView($this, $oAccount));
		}

		$aFields = [
			'provider', 'model', 'custom_url', 'api_key', 'clear_api_key', 'clear_provider', 'provider_configs',
			'summary_enabled', 'draft_enabled', 'qa_enabled',
			'summary_provider', 'summary_model', 'draft_provider', 'draft_model', 'qa_provider', 'qa_model',
			'context_window', 'cache_ttl', 'pii_scrubbing', 'scrub_emails', 'enforce_zdr',
			'gdpr_consent', 'summary_language', 'webhook_url', 'webhook_secret', 'clear_webhook_secret',
			'monthly_token_budget',
		];
		$aClean = [];
		foreach ($aFields as $sField) {
			$mVal = $this->jsonParam($sField);
			if (null !== $mVal) {
				$aClean[$sField] = $mVal;
			}
		}
		return $this->jsonResponse(__FUNCTION__, $this->service()->saveUserConfig($this, $oAccount, $aClean));
	}

	public function DoPluginAiConsent(): array
	{
		$oAccount = $this->requireSessionAndCsrf();
		$sMode = \strtolower(\trim((string) $this->jsonParam('mode', '')));
		if ('get' === $sMode || null === $this->jsonParam('consent')) {
			$aCfg = $this->service()->loadRuntimeConfig($this, $oAccount);
			return $this->jsonResponse(__FUNCTION__, [
				'ok' => true,
				'gdpr_consent' => $aCfg['gdpr_consent'],
				'gdpr_consent_at' => $aCfg['gdpr_consent_at'],
				'gdpr_consent_version' => $aCfg['gdpr_consent_version'],
			]);
		}
		$bConsent = !empty($this->jsonParam('consent'));
		return $this->jsonResponse(__FUNCTION__, $this->service()->recordConsent($this, $oAccount, $bConsent));
	}

	public function DoPluginAiTestConnection(): array
	{
		$oAccount = $this->requireSessionAndCsrf();
		$aOverrides = [];
		foreach (['provider', 'model', 'custom_url', 'api_key'] as $sKey) {
			$mVal = $this->jsonParam($sKey);
			if (null !== $mVal) {
				$aOverrides[$sKey] = $mVal;
			}
		}
		return $this->jsonResponse(__FUNCTION__, $this->service()->testConnection($this, $oAccount, $aOverrides));
	}

	public function DoPluginAiSummary(): array
	{
		$oAccount = $this->requireSessionAndCsrf();
		$oActions = $this->initImap($oAccount);

		$sFolder = \trim((string) $this->jsonParam('folder', ''));
		$iUid = (int) $this->jsonParam('uid', 0);
		$aThreadUids = $this->jsonParam('thread_uids', []);
		$bForce = !empty($this->jsonParam('force_refresh', $this->jsonParam('force', false)));
		$bIncludeThread = !empty($this->jsonParam('include_thread', false))
			|| 'thread' === \strtolower((string) $this->jsonParam('scope', ''));

		if ('' === $sFolder || $iUid <= 0) {
			return $this->jsonResponse(__FUNCTION__, [
				'ok' => false,
				'error_code' => 'invalid_params',
				'error_message' => 'Missing folder or message UID.',
			]);
		}

		return $this->jsonResponse(
			__FUNCTION__,
			$this->service()->summarizeEmail(
				$this,
				$oActions,
				$oAccount,
				$sFolder,
				$iUid,
				$bIncludeThread,
				$bForce,
				\is_array($aThreadUids) ? $aThreadUids : []
			)
		);
	}

	public function DoPluginAiDraft(): array
	{
		$oAccount = $this->requireSessionAndCsrf();
		$oActions = $this->Manager()->Actions();

		$aInput = [
			'prompt' => (string) $this->jsonParam('prompt', ''),
			'refinement_action' => (string) $this->jsonParam('refinement_action', 'generate'),
			'current_subject' => (string) $this->jsonParam('current_subject', ''),
			'current_body' => (string) $this->jsonParam('current_body', ''),
			'thread_context' => (string) $this->jsonParam('thread_context', ''),
			'include_thread_context' => !empty($this->jsonParam('include_thread_context', false)),
			'known_names' => $this->jsonParam('known_names', []),
		];

		return $this->jsonResponse(__FUNCTION__, $this->service()->generateDraft($this, $oActions, $oAccount, $aInput));
	}

	/**
	 * Handles Server-Sent Events (SSE) Q&A streaming via ./?/PluginAiQa.
	 */
	public function DoPluginAiQaStream(): bool
	{
		try {
			$aPayload = [];
			$sRawBody = @\file_get_contents('php://input');
			if (\is_string($sRawBody) && '' !== \trim($sRawBody)) {
				$aDecoded = \json_decode($sRawBody, true);
				if (\is_array($aDecoded)) {
					$aPayload = $aDecoded;
				}
			}
			if (empty($aPayload)) {
				$aPayload = $_POST ?: $_GET;
			}

			$oAccount = $this->requireSessionAndCsrf($aPayload);
			$oActions = $this->initImap($oAccount);

			while (\ob_get_level() > 0) {
				@\ob_end_clean();
			}
			\header('Content-Type: text/event-stream; charset=utf-8');
			\header('Cache-Control: no-cache, no-store, must-revalidate');
			\header('X-Accel-Buffering: no');
			\header('Connection: keep-alive');
			@\ini_set('output_buffering', 'off');
			@\ini_set('zlib.output_compression', '0');

			$sFolder = \trim((string) ($aPayload['folder'] ?? ''));
			$iUid = (int) ($aPayload['uid'] ?? 0);
			$sQuestion = (string) ($aPayload['question'] ?? '');
			$aHistory = \is_array($aPayload['history'] ?? null) ? $aPayload['history'] : [];
			$bThread = !empty($aPayload['include_thread']);
			$aThreadUids = \is_array($aPayload['thread_uids'] ?? null) ? $aPayload['thread_uids'] : [];

			$fnEmit = static function (array $aFrame): void {
				echo 'data: ' . \json_encode($aFrame, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) . "\n\n";
				@\flush();
			};

			if ('' === $sFolder || $iUid <= 0) {
				$fnEmit([
					'ok' => false,
					'error_code' => 'invalid_params',
					'error_message' => 'Missing folder or message UID.',
					'done' => true,
				]);
				exit;
			}

			$this->service()->streamQa(
				$this,
				$oActions,
				$oAccount,
				$sFolder,
				$iUid,
				$sQuestion,
				$aHistory,
				$bThread,
				$aThreadUids,
				$fnEmit
			);
		} catch (\Throwable $e) {
			while (\ob_get_level() > 0) {
				@\ob_end_clean();
			}
			\header('Content-Type: text/event-stream; charset=utf-8');
			echo 'data: ' . \json_encode([
				'ok' => false,
				'error_code' => 'stream_error',
				'error_message' => $e->getMessage(),
				'done' => true,
			], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) . "\n\n";
			@\flush();
		}
		exit;
	}

	public function DoPluginAiBatch(): array
	{
		$oAccount = $this->requireSessionAndCsrf();
		$oActions = $this->initImap($oAccount);

		$aItems = $this->jsonParam('messages', []);
		$bForce = !empty($this->jsonParam('force_refresh', $this->jsonParam('force', false)));

		if (!\is_array($aItems) || empty($aItems)) {
			return $this->jsonResponse(__FUNCTION__, [
				'ok' => false,
				'error_code' => 'invalid_params',
				'error_message' => 'Select at least one email to summarize.',
			]);
		}

		return $this->jsonResponse(
			__FUNCTION__,
			$this->service()->summarizeCollection($this, $oActions, $oAccount, $aItems, $bForce)
		);
	}

	public function DoPluginAiFeedback(): array
	{
		$oAccount = $this->requireSessionAndCsrf();
		$sFeature = \trim((string) $this->jsonParam('feature', 'summary'));
		$sRating = \trim((string) $this->jsonParam('rating', 'up'));
		$sReason = \trim((string) $this->jsonParam('reason', ''));

		return $this->jsonResponse(__FUNCTION__, $this->service()->submitFeedback($this, $oAccount, $sFeature, $sRating, $sReason));
	}

	public function DoPluginAiExportWebhook(): array
	{
		$oAccount = $this->requireSessionAndCsrf();
		$aItem = $this->jsonParam('item', []);
		$aMeta = $this->jsonParam('meta', []);

		if (!\is_array($aItem) || empty($aItem['task'])) {
			return $this->jsonResponse(__FUNCTION__, [
				'ok' => false,
				'error_code' => 'invalid_params',
				'error_message' => 'Missing action item task.',
			]);
		}

		return $this->jsonResponse(
			__FUNCTION__,
			$this->service()->exportActionItemWebhook($this, $oAccount, $aItem, \is_array($aMeta) ? $aMeta : [])
		);
	}

	public function DoPluginAiPurgeData(): array
	{
		$oAccount = $this->requireSessionAndCsrf();
		$bOptOut = !empty($this->jsonParam('opt_out', false));
		return $this->jsonResponse(__FUNCTION__, $this->service()->purgeAccountData($this, $oAccount, $bOptOut));
	}

	public function DoPluginAiExportTelemetry(): array
	{
		$oAccount = $this->requireSessionAndCsrf();
		return $this->jsonResponse(__FUNCTION__, $this->service()->exportTelemetryAndComplianceData($this, $oAccount));
	}

	private function requireSessionAndCsrf(array $aFallbackPayload = []): \RainLoop\Model\Account
	{
		$oActions = $this->Manager()->Actions();
		$oAccount = $oActions->getAccountFromToken(true);
		if (!$oAccount) {
			throw new ClientException(Notifications::AuthError);
		}

		$sExpectedToken = \RainLoop\Utils::GetCsrfToken();
		$sProvidedToken = $_SERVER['HTTP_X_SM_TOKEN']
			?? ($this->jsonParam('csrf_token', '')
				?: ($this->jsonParam('XToken', '')
					?: ($aFallbackPayload['csrf_token'] ?? ($aFallbackPayload['XToken'] ?? ($_POST['XToken'] ?? ($_GET['XToken'] ?? ''))))));
		if (!\is_string($sProvidedToken) || '' === $sProvidedToken || !\hash_equals($sExpectedToken, $sProvidedToken)) {
			throw new ClientException(Notifications::InvalidToken, null, 'CSRF token verification failed');
		}

		return $oAccount;
	}

	private function initImap(\RainLoop\Model\Account $oAccount): \RainLoop\Actions
	{
		$oActions = $this->Manager()->Actions();
		$oImap = $oActions->ImapClient();
		if (!$oImap->IsLoggined()) {
			try {
				$oAccount->ImapConnectAndLogin($oActions->Plugins(), $oImap, $oActions->Config());
			} catch (\MailSo\Net\Exceptions\ConnectionException $oException) {
				throw new ClientException(Notifications::ConnectionError, $oException);
			} catch (\Throwable $oException) {
				throw new ClientException(Notifications::AuthError, $oException);
			}
		}
		return $oActions;
	}

	private function service(): AiSuiteService
	{
		if (null === $this->oService) {
			$this->loadLibrary();
			$oCacher = null;
			$oStorage = null;
			try {
				if ($this->Manager()) {
					$oActions = $this->Manager()->Actions();
					$oCacher = $oActions->Cacher();
					$oStorage = $oActions->StorageProvider();
				}
			} catch (\Throwable $e) {
				$oCacher = null;
				$oStorage = null;
			}
			$this->oService = new AiSuiteService(
				new Cache(null, $oCacher),
				new Telemetry(null, $oStorage)
			);
		}
		return $this->oService;
	}

	private function loadLibrary(): void
	{
		static $bLoaded = false;
		if ($bLoaded) {
			return;
		}
		$bLoaded = true;
		require_once __DIR__ . '/lib/Crypto.php';
		require_once __DIR__ . '/lib/Sanitizer.php';
		require_once __DIR__ . '/lib/Chunker.php';
		require_once __DIR__ . '/lib/SchemaValidator.php';
		require_once __DIR__ . '/lib/Cache.php';
		require_once __DIR__ . '/lib/Telemetry.php';
		require_once __DIR__ . '/lib/HttpClient.php';
		require_once __DIR__ . '/lib/ProviderRegistry.php';
		require_once __DIR__ . '/lib/ThreadAndContext.php';
		require_once __DIR__ . '/lib/AiSuiteService.php';
	}
}
