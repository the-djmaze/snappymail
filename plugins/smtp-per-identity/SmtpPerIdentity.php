<?php

/**
 * Rule handling for the SMTP per Identity plugin.
 *
 * A rule maps a From address to the SMTP server it should leave through:
 *
 *   "sender@example.org": {
 *       "host": "smtp.example.org",
 *       "port": 465,
 *       "secure": "ssl",      // ssl | starttls | none | detect
 *       "auth": true,
 *       "user": "sender@example.org",
 *       "pass": "secret"
 *   }
 *
 * Keys are matched case-insensitively and support "*" (e.g. "*@example.org").
 */
class SmtpPerIdentity
{
	const SECURE = array('ssl', 'starttls', 'none', 'detect');

	private static function secure($mSecure): string
	{
		$sSecure = \strtolower(\trim((string) $mSecure));
		if ('tls' === $sSecure) {
			$sSecure = 'starttls';
		}
		return \in_array($sSecure, self::SECURE, true) ? $sSecure : 'ssl';
	}

	/**
	 * The first rule whose From pattern matches $sFrom, defaults applied.
	 */
	public static function match(array $aRules, string $sFrom): ?array
	{
		$sFrom = \strtolower(\trim($sFrom));
		if ('' === $sFrom) {
			return null;
		}

		foreach ($aRules as $sPattern => $aRule) {
			if (!\is_string($sPattern) || '' === \trim($sPattern)
			 || !\is_array($aRule) || empty($aRule['host'])) {
				continue;
			}
			$sFound = '';
			if (!\RainLoop\Plugins\Helper::ValidateWildcardValues(
				$sFrom, \strtolower(\trim($sPattern)), $sFound)) {
				continue;
			}

			$aRule = \array_merge(array(
				'host' => '',
				'port' => 465,
				'secure' => 'ssl',
				'auth' => true,
				'user' => $sFrom,
				'pass' => ''
			), $aRule);

			$iPort = (int) $aRule['port'];
			$sSecure = self::secure($aRule['secure']);

			return array(
				'host' => \trim((string) $aRule['host']),
				'port' => (0 < $iPort && 65536 > $iPort) ? $iPort : 465,
				'secure' => $sSecure,
				'auth' => (bool) $aRule['auth'],
				'user' => \trim((string) $aRule['user']) ?: $sFrom,
				'pass' => (string) $aRule['pass'],
				'from' => $sFrom
			);
		}

		return null;
	}

	/**
	 * Rules from the settings form. An empty host drops the rule, an empty
	 * password keeps the stored one, so the form never has to show passwords.
	 */
	public static function sanitize($mRules, array $aOld): array
	{
		$aNew = array();
		if (!\is_array($mRules)) {
			return $aNew;
		}

		foreach ($mRules as $aRule) {
			if (!\is_array($aRule)) {
				continue;
			}
			$sEmail = \strtolower(\trim((string) ($aRule['email'] ?? '')));
			$sHost = \trim((string) ($aRule['host'] ?? ''));
			if ('' === $sEmail || '' === $sHost) {
				continue;
			}

			$iPort = (int) ($aRule['port'] ?? 465);
			$sSecure = self::secure($aRule['secure'] ?? 'ssl');
			$sPass = (string) ($aRule['pass'] ?? '');
			if ('' === $sPass && !empty($aOld[$sEmail]['pass'])) {
				$sPass = (string) $aOld[$sEmail]['pass'];
			}

			$aNew[$sEmail] = array(
				'host' => $sHost,
				'port' => (0 < $iPort && 65536 > $iPort) ? $iPort : 465,
				'secure' => $sSecure,
				'auth' => !isset($aRule['auth']) || $aRule['auth'],
				'user' => \trim((string) ($aRule['user'] ?? '')) ?: $sEmail,
				'pass' => $sPass
			);
		}

		return $aNew;
	}
}
