<?php

use SnappyMail\SensitiveString;

/**
 * Change Password driver for OVHcloud MX Plan email accounts.
 *
 * Uses the OVHcloud API v6:
 *   POST /email/domain/{domain}/account/{accountName}/changePassword
 *
 * Create an API key restricted to that call only, for example at
 * https://eu.api.ovh.com/createToken/ with the right
 *   POST /email/domain/example.com/account/{accountName}/changePassword
 * where {accountName} is replaced by a star to allow every account of the domain.
 * Never use the credentials of the OVHcloud customer account.
 *
 * OVHcloud applies the change asynchronously: the new password is
 * usually active after a few minutes.
 */
class ChangePasswordOvhDriver
{
	const
		NAME        = 'OVH',
		AUTHOR      = 'raphaelh',
		URL         = 'https://github.com/the-djmaze/snappymail/pull/2197',
		DESCRIPTION = 'Change the password of OVHcloud MX Plan email accounts through the OVHcloud API. The new password is active after a few minutes.',
		REQUIRED    = '3.0.1';

	const ENDPOINTS = [
		'ovh-eu' => 'https://eu.api.ovh.com/1.0',
		'ovh-ca' => 'https://ca.api.ovh.com/1.0',
	];

	private string $sEndpoint;
	private string $sAppKey;
	private string $sAppSecret;
	private string $sConsumerKey;

	/**
	 * @var \MailSo\Log\Logger|null
	 */
	private $oLogger = null;

	function __construct(\RainLoop\Config\Plugin $oConfig, ?\MailSo\Log\Logger $oLogger)
	{
		$this->oLogger = $oLogger;
		$sEndpoint = (string) $oConfig->Get('plugin', 'ovh_endpoint', 'ovh-eu');
		$this->sEndpoint = static::ENDPOINTS[$sEndpoint] ?? static::ENDPOINTS['ovh-eu'];
		$this->sAppKey = \trim((string) $oConfig->Get('plugin', 'ovh_application_key', ''));
		$this->sAppSecret = \trim((string) $oConfig->Get('plugin', 'ovh_application_secret', ''));
		$this->sConsumerKey = \trim((string) $oConfig->Get('plugin', 'ovh_consumer_key', ''));
	}

	public static function isSupported(): bool
	{
		return $this->httpRequest(0)->supportsSSL();
	}

	public static function configMapping(): array
	{
		return array(
			\RainLoop\Plugins\Property::NewInstance('ovh_endpoint')
				->SetLabel('OVHcloud API endpoint')
				->SetType(\RainLoop\Enumerations\PluginPropertyType::SELECTION)
				->SetOptions(\array_keys(static::ENDPOINTS))
				->SetDefaultValue('ovh-eu'),
			\RainLoop\Plugins\Property::NewInstance('ovh_application_key')
				->SetLabel('Application Key'),
			\RainLoop\Plugins\Property::NewInstance('ovh_application_secret')
				->SetLabel('Application Secret')
				->SetType(\RainLoop\Enumerations\PluginPropertyType::PASSWORD),
			\RainLoop\Plugins\Property::NewInstance('ovh_consumer_key')
				->SetLabel('Consumer Key')
				->SetType(\RainLoop\Enumerations\PluginPropertyType::PASSWORD)
				->SetDescription('Restrict the key to POST /email/domain/{domain}/account/*/changePassword'),
		);
	}

	public function ChangePassword(\RainLoop\Model\Account $oAccount, SensitiveString $oPrevPassword, SensitiveString $oNewPassword): bool
	{
		if (!$this->sAppKey || !$this->sAppSecret || !$this->sConsumerKey) {
			$this->log('OVH: API keys are not configured');
			return false;
		}

		$sEmail = \strtolower(\trim($oAccount->Email()));
		$iPos = \strrpos($sEmail, '@');
		if (false === $iPos) {
			$this->log("OVH: invalid email address {$sEmail}");
			return false;
		}
		$sUser = \substr($sEmail, 0, $iPos);
		$sDomain = \substr($sEmail, $iPos + 1);

		$sUrl = $this->sEndpoint . '/email/domain/' . \rawurlencode($sDomain)
			. '/account/' . \rawurlencode($sUser) . '/changePassword';
		$sBody = \json_encode(['password' => $oNewPassword->getValue()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

		$iTime = $this->serverTime();
		$sSignature = '$1$' . \sha1(\implode('+', [
			$this->sAppSecret, $this->sConsumerKey, 'POST', $sUrl, $sBody, $iTime
		]));

		$sResult = '';
		$iStatus = 0;
		$sError = '';
		try {
			$oResponse = $this->httpRequest(20)->doRequest('POST', $sUrl, $sBody, [
				'Content-Type: application/json',
				'X-Ovh-Application: ' . $this->sAppKey,
				'X-Ovh-Consumer: ' . $this->sConsumerKey,
				'X-Ovh-Timestamp: ' . $iTime,
				'X-Ovh-Signature: ' . $sSignature,
			]);
			if ($oResponse) {
				$iStatus = $oResponse->status;
				$sResult = $oResponse->body;
			}
		} catch (\Throwable $e) {
			$sError = $e->getMessage();
		}
		$sBody = '';

		if (200 === $iStatus) {
			// OVHcloud creates a task: the new password is active after a few minutes.
			// Its id helps to follow the task in the OVHcloud control panel.
			$sTask = '';
			if (\is_string($sResult) && ($aResult = \json_decode($sResult, true)) && isset($aResult['id']) && \is_scalar($aResult['id'])) {
				$sTask = " (task {$aResult['id']})";
			}
			$this->log("OVH: password change requested for {$sEmail}{$sTask}");
			return true;
		}

		$sMessage = $sError;
		if (\is_string($sResult) && ($aResult = \json_decode($sResult, true)) && isset($aResult['message'])) {
			$sMessage = $aResult['message'];
		}
		$this->log("OVH: password change failed for {$sEmail} (HTTP {$iStatus}): {$sMessage}");
		return false;
	}

	/**
	 * OVHcloud server time, so that the signature does not depend on the local clock.
	 */
	private function serverTime(): int
	{
		try {
			$oResponse = $this->httpRequest(10)->doRequest('GET', $this->sEndpoint . '/auth/time');
			if ($oResponse && 200 === $oResponse->status && \is_numeric(\trim($oResponse->body))) {
				return (int) \trim($oResponse->body);
			}
		} catch (\Throwable $e) {
		}
		return \time();
	}

	private function httpRequest(int $iTimeout): \SnappyMail\HTTP\Request
	{
		$oHttp = \SnappyMail\HTTP\Request::factory();
		$oHttp->timeout = $iTimeout;
		$oHttp->verify_peer = true;
		return $oHttp;
	}

	private function log(string $sMessage): void
	{
		if ($this->oLogger) {
			$this->oLogger->Write($sMessage);
		}
	}
}
