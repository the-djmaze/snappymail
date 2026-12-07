<?php

namespace OCA\SnappyMail\Util;

class Tachyon
{
	/**
	 * Imports data from Tachyon
	 * skips: /data/appdata_tachyon/_data_/_default_/configs/application.ini
	 * skips: /data/appdata_tachyon/_data_/_default_/domains/disabled
	 * skips: /data/appdata_tachyon/SALT.php
	 * skips: /data/appdata_tachyon/index.html
	 * skips: /data/appdata_tachyon/INSTALLED
	 * skips: /data/appdata_tachyon/index.php
	 */
	public static function import(bool $override = false): array
	{
		$dir_snappy = SnappyMailHelper::getAppDataFolder();
		$dir_tachyon = SnappyMailHelper::getDataDirectory() . '/appdata_tachyon';
		$result = [];
		$tachyon_plugins = [];
		if (\is_dir($dir_tachyon)) {
			\is_dir($dir_snappy) || \mkdir($dir_snappy, 0755, true);
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator($dir_tachyon, \RecursiveDirectoryIterator::SKIP_DOTS),
				\RecursiveIteratorIterator::SELF_FIRST
			);
			foreach ($iterator as $item) {
				$target = $dir_snappy . $iterator->getSubPathname();
				if (\preg_match('@/plugins/([^/]+)@', $target, $match)) {
					$tachyon_plugins[$match[1]] = $match[1];
				} else if (!\strpos($target, '/cache/')) {
					if ($item->isDir()) {
						\is_dir($target) || \mkdir($target, 0755, true);
					} else if (\file_exists($target)) {
						if ($override) {
							\file_put_contents($target, \file_get_contents($item));
							$result[] = "override: {$target}";
						} else {
							$result[] = "skipped : {$target}";
						}
					} else {
						\copy($item, $target);
						$result[] = "copied  : {$target}";
					}
				}
			}
		}

//		$password = APP_PRIVATE_DATA . 'admin_password.txt';
//		\is_file($password) && \unlink($password);

		SnappyMailHelper::loadApp();

		// Attempt to install same plugins as Tachyon
		if ($tachyon_plugins) {
			foreach (\SnappyMail\Repository::getPackagesList()['List'] as $plugin) {
				if (\in_array($plugin['id'], $tachyon_plugins)) {
					$result[] = "install plugin : {$plugin['id']}";
					\SnappyMail\Repository::installPackage('plugin', $plugin['id']);
					unset($tachyon_plugins[$plugin['id']]);
				}
			}
			foreach ($tachyon_plugins as $plugin) {
				$result[] = "skipped plugin : {$plugin}";
			}
		}

		$oConfig = \RainLoop\Api::Config();
		$oConfig->Set('webmail', 'theme', 'NextcloudV25+');
		$oConfig->Save();

		return $result;
	}
}
