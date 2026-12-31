<?php

interface TwoFactorAuthInterface
{
	public function Label(): string;
	public function VerifyCode(\RainLoop\Model\MainAccount $oAccount, string $sSecret, string $sCode): bool;
	public function CreateSecret(): string;
}
