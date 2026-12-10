<?php

class ChangePasswordHestiaPlugin extends \RainLoop\Plugins\AbstractPlugin
{
	const
		NAME     = 'Change Password Hestia',
		AUTHOR   = 'Jaap Marcus',
		VERSION  = '3.0',
		RELEASE  = '2026-12-10',
		REQUIRED = '3.0.1',
		CATEGORY = 'Security',
		DESCRIPTION = 'Extension to allow users to change their passwords through HestiaCP';

	public function Supported(): string
	{
		return 'Use "Change Password" to configure';
	}
}
