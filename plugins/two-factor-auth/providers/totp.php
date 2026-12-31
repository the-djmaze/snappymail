<?php

class TwoFactorAuthTotp implements TwoFactorAuthInterface
{
	public function Label(): string
	{
		return 'Two Factor Authenticator Code';
	}

	public function VerifyCode(\RainLoop\Model\MainAccount $oAccount, string $sSecret, string $sCode): bool
	{
		return \is_callable('\\SnappyMail\\TOTP::verifyLimited')
			? \SnappyMail\TOTP::verifyLimited(\sha1(\strtolower($oAccount->EmailAscii())), $sSecret, $sCode)
			: \SnappyMail\TOTP::Verify($sSecret, $sCode);
	}

	public function CreateSecret(): string
	{
		return \SnappyMail\TOTP::CreateSecret();
	}

}
