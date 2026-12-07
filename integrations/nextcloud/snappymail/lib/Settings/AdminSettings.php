<?php
namespace OCA\SnappyMail\Settings;

use OCA\SnappyMail\Util\SnappyMailHelper;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IConfig;
use OCP\Settings\ISettings;

use OCP\IUserSession;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\App\IAppManager;
use OCP\Util;

class AdminSettings implements ISettings
{
	private IConfig $config;
	private IUserSession $userSession;
	private IGroupManager $groupManager;
	private IURLGenerator $urlGenerator;
	private IAppManager $appManager;

	public function __construct(
		IConfig $config,
		IUserSession $userSession,
		IGroupManager $groupManager,
		IURLGenerator $urlGenerator,
		IAppManager $appManager
	) {
		$this->config = $config;
		$this->userSession = $userSession;
		$this->groupManager = $groupManager;
		$this->urlGenerator = $urlGenerator;
		$this->appManager = $appManager;
	}

	public function getForm()
	{
		SnappyMailHelper::loadApp();

		$keys = [
			'snappymail-autologin',
			'snappymail-autologin-with-email',
			'snappymail-no-embed',
			'snappymail-autologin-oidc'
		];
		$parameters = [];
		foreach ($keys as $k) {
			$parameters[$k] = $this->config->getAppValue('snappymail', $k);
		}

		$uid = $this->userSession->getUser()?->getUID();
		if ($uid && $this->groupManager->isAdmin($uid)) {
//			$parameters['snappymail-admin-panel-link'] = SnappyMailHelper::getAppUrl().'?admin';
			SnappyMailHelper::loadApp();
			$parameters['snappymail-admin-panel-link'] =
				$this->urlGenerator->linkToRoute('snappymail.page.index')
				. '?' . \RainLoop\Api::Config()->Get('security', 'admin_panel_key', 'admin');
		}

		$oConfig = \RainLoop\Api::Config();
		$passfile = APP_PRIVATE_DATA . 'admin_password.txt';
		$sPassword = '';
		if (\is_file($passfile)) {
			$sPassword = \file_get_contents($passfile);
			$parameters['snappymail-admin-panel-link'] .= '#/security';
		}
		$parameters['snappymail-admin-password'] = $sPassword;

		$parameters['can-import-rainloop'] = $sPassword && \is_dir(
//			SnappyMailHelper::getAppDataFolder()
			\rtrim(\trim($this->config->getSystemValue('datadirectory', '')), '\\/')
			. '/rainloop-storage'
		);

		$parameters['can-import-tachyon'] = $sPassword && \is_dir(
//			SnappyMailHelper::getAppDataFolder()
			\rtrim(\trim($this->config->getSystemValue('datadirectory', '')), '\\/')
			. '/appdata_tachyon'
		);

		$parameters['snappymail-debug'] = $oConfig->Get('debug', 'enable', false);

		// Check for nextcloud plugin update, if so then update
		foreach (\SnappyMail\Repository::getPackagesList()['List'] as $plugin) {
			if ('nextcloud' == $plugin['id'] && $plugin['canBeUpdated']) {
				\SnappyMail\Repository::installPackage('plugin', 'nextcloud');
			}
		}

		// Prevent "Failed loading /nextcloud/snappymail/v/2.N.N/static/js/min/libs.min.js"
		$app_path = $oConfig->Get('webmail', 'app_path');
		if (!$app_path) {
			$app_path = $this->appManager->getAppWebPath('snappymail') . '/app/';
			$oConfig->Set('webmail', 'app_path', $app_path);
			$oConfig->Set('webmail', 'theme', 'NextcloudV25+');
			$oConfig->Save();
		}
		$parameters['snappymail-app_path'] = $oConfig->Get('webmail', 'app_path', false);
		$parameters['snappymail-nc-lang'] = !$oConfig->Get('webmail', 'allow_languages_on_settings', true);

		\OCP\Util::addScript('snappymail', 'snappymail');
		return new TemplateResponse('snappymail', 'admin-local', $parameters);
	}

	public function getSection()
	{
		return 'snappymail';
	}

	public function getPriority()
	{
		return 50;
	}
}
