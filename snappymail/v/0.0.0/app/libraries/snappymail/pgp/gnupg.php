<?php

namespace SnappyMail\PGP;

\defined('GNUPG_SIG_MODE_NORMAL') || \define('GNUPG_SIG_MODE_NORMAL', 0);
\defined('GNUPG_SIG_MODE_DETACH') || \define('GNUPG_SIG_MODE_DETACH', 1);
\defined('GNUPG_SIG_MODE_CLEAR') || \define('GNUPG_SIG_MODE_CLEAR', 2);

use SnappyMail\GPG\PGP as GPG;

abstract class GnuPG
{
	public static function isSupported(): bool
	{
		return GPG::isSupported() || PECL::isSupported() || Sequoia::isSupported();
	}

	private static $instances = [];
	public static function getInstance(string $homedir): ?PGPInterface
	{
		$engine = \strtolower((string) \RainLoop\Api::Config()->Get('security', 'pgp_engine', 'auto'));
		$cacheKey = "{$engine}:{$homedir}";
		if (!\array_key_exists($cacheKey, static::$instances)) {
			if ('sequoia' === $engine && Sequoia::isSupported()) {
				$sqHome = \str_replace('.gnupg', '.sequoia', $homedir);
				if ($sqHome && !\is_dir($sqHome)) {
					\RainLoop\Utils::mkdir($sqHome, false);
				}
				static::$instances[$cacheKey] = new Sequoia($sqHome);
			} else if (GPG::isSupported()) {
				static::$instances[$cacheKey] = new GPG($homedir);
			} else if (PECL::isSupported()) {
				static::$instances[$cacheKey] = new PECL($homedir);
			} else if (Sequoia::isSupported()) {
				$sqHome = \str_replace('.gnupg', '.sequoia', $homedir);
				if ($sqHome && !\is_dir($sqHome)) {
					\RainLoop\Utils::mkdir($sqHome, false);
				}
				static::$instances[$cacheKey] = new Sequoia($sqHome);
			} else {
				static::$instances[$cacheKey] = null;
			}
		}
		return static::$instances[$cacheKey];
	}
}
