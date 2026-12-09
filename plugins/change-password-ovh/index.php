<?php

class ChangePasswordOvhPlugin extends \RainLoop\Plugins\AbstractPlugin
{
	const
		NAME     = 'Change Password OVH',
		AUTHOR   = 'raphaelh',
		VERSION  = '1.0',
		RELEASE  = '2026-12-09',
		REQUIRED = '2.36.1',
		CATEGORY = 'Security',
		DESCRIPTION = 'Extension to allow users to change their passwords through the OVHcloud API (MX Plan email accounts)';

	public function Supported(): string
	{
		return 'Use Change Password plugin';
	}
}
