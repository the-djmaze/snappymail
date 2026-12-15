<?php

namespace OCA\SnappyMail\Dashboard;

use OCA\SnappyMail\AppInfo\Application;
use OCA\SnappyMail\Util\SnappyMailHelper;

use OCP\AppFramework\Services\IInitialState;
use OCP\Dashboard\IAPIWidget;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\IOptionWidget;
use OCP\Dashboard\IButtonWidget;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetOptions;
use OCP\Dashboard\Model\WidgetButton;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Util;

/**
 * Requires Nextcloud >= 27.1.0
 */
class UnreadMailWidget implements IAPIWidgetV2, IButtonWidget, IAPIWidget, IIconWidget, IOptionWidget
{
	public function __construct(
		protected IL10N $l10n,
		protected IURLGenerator $urlGenerator,
		protected IInitialState $initialState,
		protected ?string $userId
	) {
	}

	public function getId(): string
	{
		return 'snappymail-unread';
	}

	public function getTitle(): string
	{
		return $this->l10n->t('Unread mail');
	}

	public function getOrder(): int
	{
		return 3;
	}

	public function getIconClass(): string
	{
		return 'icon-mail';
	}

	public function getUrl(): ?string
	{
		return $this->urlGenerator->getAbsoluteURL($this->urlGenerator->linkToRoute('snappymail.page.index'));
	}

	public function load(): void
	{
		Util::addScript(Application::APP_ID, 'dashboard');
		// No assets need to be loaded anymore as the widget is rendered from the API
	}

	public function getItems(string $userId, ?string $since = null, int $limit = 7): array
	{
		$result = [];
		SnappyMailHelper::startApp();
		$oActions = \RainLoop\Api::Actions();
//		$oAccount = $oActions->getMainAccountFromToken(false); // Issue: when account switched, wrong email is shown
		$oAccount = $oActions->getAccountFromToken(false);
		if ($oAccount) {
			$oConfig = $oActions->Config();

			$oParams = new \MailSo\Mail\MessageListParams;
			$oParams->sFolderName = 'INBOX'; // or \All ?
			$oParams->sSearch = 'unseen';
			$oParams->oCacher = ($oConfig->Get('cache', 'enable', true) && $oConfig->Get('cache', 'server_uids', false))
				? $oActions->Cacher($oAccount) : null;
			$oParams->bUseSortIfSupported = !!$oConfig->Get('labs', 'use_imap_sort', true);
//			$oParams->sSort = 'DATE DESC';
			$oParams->iLimit = $iLimit;

			$oMailClient = $oActions->MailClient();
			if (!$oMailClient->ImapClient()->IsLoggined()) {
				$oAccount->ImapConnectAndLogin($oActions->Plugins(), $oMailClient->ImapClient(), $oConfig);
			}

			// instanceof \MailSo\Mail\MessageCollection
			$MessageCollection = $oMailClient->MessageList($oParams);

			$baseURL = $this->urlGenerator->linkToRoute('snappymail.page.index') . '#';

			foreach ($MessageCollection as $Message) {
				$result[] = new WidgetItem(
					// title
					$Message->From()->ToString(),
					// subtitle
					$Message->Subject(),
					// link
					$baseURL . '/mailbox/INBOX/m' . $Message->Uid(),
					// iconUrl use the avatar?
					'',
					// sinceId
					$Message->ETag('')
				);
			}
		}

		return $result;
	}

	public function getItemsV2(string $userId, ?string $since = null, int $limit = 7): WidgetItems
	{
		$items = $this->getItems($userId, $since, $limit);
		return new WidgetItems(
			$items,
			empty($items) ? $this->l10n->t('No messages') : '',
		);
	}

	public function getWidgetButtons(string $userId): array
	{
		return [
			new WidgetButton(
				WidgetButton::TYPE_MORE,
				$this->urlGenerator->linkToRouteAbsolute('snappymail.page.index'),
				$this->l10n->t('Open SnappyMail'),
			),

			new WidgetButton(
				WidgetButton::TYPE_SETUP,
//				$this->urlGenerator->linkToRouteAbsolute('snappymail.page.index'),
				$this->urlGenerator->linkToRouteAbsolute(
					'settings.PersonalSettings.index',
					['section' => 'snappymail']
				),
				$this->l10n->t('Set up an account'),
			)
		];
	}

	public function getIconUrl(): string
	{
		SnappyMailHelper::loadApp();
//		return $this->urlGenerator->getAbsoluteURL(
		return \RainLoop\Utils::WebStaticPath('images/snappymail-logo.png');
	}

	public function getWidgetOptions(): WidgetOptions
	{
		return new WidgetOptions(true);
	}
}
