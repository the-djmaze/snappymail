<?php

namespace Plugins\ScheduledSend;

/**
 * File based queue of scheduled messages.
 *
 * <base>/cron.pub          public key (hex) of the cron secret
 * <base>/cron.lock         lock of the cron run
 * <base>/jobs/<id>/        waiting or failed jobs
 * <base>/sending/<id>/     jobs claimed by a sender
 *
 * A job directory contains:
 *   meta.json     plain: id, owner, account, at, next, state, tries, error, size
 *   info.bin      encrypted: envelope, subject, folders
 *   mime.bin      encrypted: the message as it must be sent
 *   cred.bin      sealed: account credentials, only the cron secret opens it
 *   claimed       time the job was claimed
 *   data.started  written just before the SMTP DATA command
 */
class Queue
{
	const
		// Seconds after which a claimed job is considered dead
		STALE = 900,
		// Seconds to wait before each retry
		BACKOFF = [60, 300, 900, 3600, 10800];

	private string $sBase;

	public function __construct(?string $sBase = null)
	{
		$this->sBase = \rtrim($sBase ?: \APP_PRIVATE_DATA . 'scheduled-send', '/');
		foreach (['', '/jobs', '/sending'] as $sDir) {
			if (!\is_dir($this->sBase . $sDir) && !\mkdir($this->sBase . $sDir, 0700, true) && !\is_dir($this->sBase . $sDir)) {
				throw new \RuntimeException('Scheduled send: cannot create the queue directory');
			}
		}
	}

	/**
	 * Encryption of the message itself.
	 * The key is derived from APP_SALT, so that both the user session
	 * (cancel, send now) and the cron can read it.
	 */

	private static function dataKey(): string
	{
		return \hash('sha256', 'scheduled-send/data/' . \APP_SALT, true);
	}

	public static function encrypt(string $sData): string
	{
		$sNonce = \random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
		return $sNonce . \sodium_crypto_secretbox($sData, $sNonce, static::dataKey());
	}

	public static function decrypt(string $sData): ?string
	{
		if (\strlen($sData) <= \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
			return null;
		}
		$sResult = \sodium_crypto_secretbox_open(
			\substr($sData, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
			\substr($sData, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
			static::dataKey()
		);
		return false === $sResult ? null : $sResult;
	}

	/**
	 * Sealing of the credentials.
	 * The server only knows the public key: it can seal, not open.
	 * The private key is derived from the secret that the cron sends.
	 */

	private static function keypair(#[\SensitiveParameter] string $sSecret): string
	{
		return \sodium_crypto_box_seed_keypair(\hash('sha256', 'scheduled-send/cron/' . $sSecret, true));
	}

	public function publicKey(): string
	{
		$sFile = $this->sBase . '/cron.pub';
		$sKey = \is_file($sFile) ? \trim((string) \file_get_contents($sFile)) : '';
		return \preg_match('/^[a-f0-9]{64}$/', $sKey) ? \hex2bin($sKey) : '';
	}

	public function isConfigured(): bool
	{
		return '' !== $this->publicKey();
	}

	public function setSecret(#[\SensitiveParameter] string $sSecret): void
	{
		$sKey = \bin2hex(\sodium_crypto_box_publickey(static::keypair($sSecret)));
		$this->write($this->sBase . '/cron.pub', $sKey);
	}

	public function checkSecret(#[\SensitiveParameter] string $sSecret): bool
	{
		$sKey = $this->publicKey();
		return '' !== $sKey && '' !== $sSecret
			&& \hash_equals($sKey, \sodium_crypto_box_publickey(static::keypair($sSecret)));
	}

	public function seal(#[\SensitiveParameter] array $aCredentials): string
	{
		$sKey = $this->publicKey();
		if ('' === $sKey) {
			throw new \RuntimeException('Scheduled send: the cron secret is not configured');
		}
		return \sodium_crypto_box_seal(\json_encode($aCredentials), $sKey);
	}

	public static function unseal(string $sSealed, #[\SensitiveParameter] string $sSecret): ?array
	{
		$sResult = \sodium_crypto_box_seal_open($sSealed, static::keypair($sSecret));
		$aResult = false === $sResult ? null : \json_decode($sResult, true);
		return \is_array($aResult) ? $aResult : null;
	}

	/**
	 * Jobs
	 */

	public static function validId(string $sId): bool
	{
		return 1 === \preg_match('/^[a-f0-9]{24}$/', $sId);
	}

	private function dir(string $sId, bool $bSending = false): string
	{
		if (!static::validId($sId)) {
			throw new \InvalidArgumentException('Scheduled send: invalid id');
		}
		return $this->sBase . ($bSending ? '/sending/' : '/jobs/') . $sId;
	}

	private function write(string $sFile, string $sData): void
	{
		$sTmp = $sFile . '.' . \bin2hex(\random_bytes(4)) . '.tmp';
		if (false === \file_put_contents($sTmp, $sData) || !\rename($sTmp, $sFile)) {
			@\unlink($sTmp);
			throw new \RuntimeException('Scheduled send: cannot write to the queue');
		}
	}

	private static function removeDir(string $sDir): void
	{
		foreach (\is_dir($sDir) ? \scandir($sDir) : [] as $sFile) {
			\is_file("{$sDir}/{$sFile}") && @\unlink("{$sDir}/{$sFile}");
		}
		@\rmdir($sDir);
	}

	/**
	 * @return string id of the new job
	 */
	public function add(array $aMeta, array $aInfo, string $sMime, #[\SensitiveParameter] array $aCredentials): string
	{
		$sId = \bin2hex(\random_bytes(12));
		$sSealed = $this->seal($aCredentials);
		$sMime = static::encrypt($sMime);
		$aMeta = \array_merge($aMeta, [
			'id' => $sId,
			'created' => \time(),
			'next' => $aMeta['at'],
			'state' => 'pending',
			'tries' => 0,
			'error' => '',
			'size' => \strlen($sMime)
		]);
		// Build it aside, so that the cron never sees half a job
		$sTmp = $this->sBase . '/jobs/.tmp-' . $sId;
		try {
			if (!\mkdir($sTmp, 0700)) {
				throw new \RuntimeException('Scheduled send: cannot write to the queue');
			}
			$this->write($sTmp . '/meta.json', \json_encode($aMeta));
			$this->write($sTmp . '/info.bin', static::encrypt(\json_encode($aInfo)));
			$this->write($sTmp . '/mime.bin', $sMime);
			$this->write($sTmp . '/cred.bin', $sSealed);
			if (!\rename($sTmp, $this->dir($sId))) {
				throw new \RuntimeException('Scheduled send: cannot write to the queue');
			}
		} catch (\Throwable $e) {
			static::removeDir($sTmp);
			throw $e;
		}
		return $sId;
	}

	public function meta(string $sId, bool $bSending = false): ?array
	{
		$sFile = $this->dir($sId, $bSending) . '/meta.json';
		$aMeta = \is_file($sFile) ? \json_decode((string) \file_get_contents($sFile), true) : null;
		return \is_array($aMeta) && isset($aMeta['id'], $aMeta['owner'], $aMeta['at']) ? $aMeta : null;
	}

	/**
	 * @return array[] meta of the waiting and failed jobs, oldest first
	 */
	public function all(?string $sOwner = null): array
	{
		$aResult = [];
		foreach (\glob($this->sBase . '/jobs/*', \GLOB_ONLYDIR) ?: [] as $sDir) {
			$sId = \basename($sDir);
			$aMeta = static::validId($sId) ? $this->meta($sId) : null;
			if ($aMeta && (null === $sOwner || $sOwner === $aMeta['owner'])) {
				$aResult[] = $aMeta;
			}
		}
		\usort($aResult, fn($a, $b) => $a['at'] <=> $b['at']);
		return $aResult;
	}

	/**
	 * @return array[] meta of the jobs that must be sent now
	 */
	public function due(int $iTime): array
	{
		return \array_values(\array_filter($this->all(),
			fn($aMeta) => 'pending' === $aMeta['state'] && $aMeta['next'] <= $iTime));
	}

	public function info(string $sId, bool $bSending = false): ?array
	{
		$sFile = $this->dir($sId, $bSending) . '/info.bin';
		$sData = \is_file($sFile) ? static::decrypt((string) \file_get_contents($sFile)) : null;
		$aInfo = null === $sData ? null : \json_decode($sData, true);
		return \is_array($aInfo) ? $aInfo : null;
	}

	public function mime(string $sId, bool $bSending = false): ?string
	{
		$sFile = $this->dir($sId, $bSending) . '/mime.bin';
		return \is_file($sFile) ? static::decrypt((string) \file_get_contents($sFile)) : null;
	}

	public function sealedCredentials(string $sId, bool $bSending = false): string
	{
		$sFile = $this->dir($sId, $bSending) . '/cred.bin';
		return \is_file($sFile) ? (string) \file_get_contents($sFile) : '';
	}

	/**
	 * Seal the current credentials of an account in all its waiting jobs,
	 * so that a changed password does not break them.
	 */
	public function reseal(string $sAccount, #[\SensitiveParameter] array $aCredentials): void
	{
		if (!$this->isConfigured()) {
			return;
		}
		foreach ($this->all() as $aMeta) {
			if ($sAccount === ($aMeta['account'] ?? '') && 'pending' === $aMeta['state']) {
				try {
					$this->write($this->dir($aMeta['id']) . '/cred.bin', $this->seal($aCredentials));
				} catch (\Throwable $e) {
					// The job was claimed in the meantime
				}
			}
		}
	}

	/**
	 * Take a job, atomically: only one process can succeed.
	 */
	public function claim(string $sId): bool
	{
		$sTarget = $this->dir($sId, true);
		if (!@\rename($this->dir($sId), $sTarget)) {
			return false;
		}
		@\file_put_contents($sTarget . '/claimed', (string) \time());
		return true;
	}

	/**
	 * Called just before the message data is sent.
	 * From here a failure may mean that the message was delivered.
	 */
	public function markDataStarted(string $sId): void
	{
		if (false === \file_put_contents($this->dir($sId, true) . '/data.started', (string) \time())) {
			throw new \RuntimeException('Scheduled send: cannot write to the queue');
		}
	}

	public function clearDataStarted(string $sId): void
	{
		@\unlink($this->dir($sId, true) . '/data.started');
	}

	/**
	 * Put a claimed job back in the queue.
	 */
	public function release(string $sId, ?array $aMeta = null): void
	{
		$sDir = $this->dir($sId, true);
		if ($aMeta) {
			$this->write($sDir . '/meta.json', \json_encode($aMeta));
		}
		@\unlink($sDir . '/claimed');
		@\unlink($sDir . '/data.started');
		\rename($sDir, $this->dir($sId));
	}

	/**
	 * Put a claimed job back in the queue after a failure.
	 * @param bool $bRetry false when the job must not be sent again automatically
	 */
	public function fail(string $sId, string $sError, bool $bRetry): void
	{
		$aMeta = $this->meta($sId, true);
		if (!$aMeta) {
			return;
		}
		$aMeta['error'] = \mb_strimwidth($sError, 0, 500, '…');
		$iTries = ++$aMeta['tries'];
		if ($bRetry && $iTries <= \count(static::BACKOFF)) {
			$aMeta['next'] = \time() + static::BACKOFF[$iTries - 1];
		} else {
			$aMeta['state'] = 'failed';
		}
		$this->release($sId, $aMeta);
	}

	/**
	 * Remove a claimed job.
	 */
	public function finish(string $sId): void
	{
		static::removeDir($this->dir($sId, true));
	}

	/**
	 * Handle the jobs whose sender died.
	 */
	public function recoverStale(): void
	{
		foreach (\glob($this->sBase . '/sending/*', \GLOB_ONLYDIR) ?: [] as $sDir) {
			$sId = \basename($sDir);
			if (!static::validId($sId)) {
				continue;
			}
			$iClaimed = \is_file($sDir . '/claimed') ? (int) \file_get_contents($sDir . '/claimed') : (int) \filemtime($sDir);
			if ($iClaimed + static::STALE > \time()) {
				continue;
			}
			if (\is_file($sDir . '/data.started')) {
				// Maybe delivered: never send it again automatically
				$this->fail($sId, 'The sending was interrupted, the message may have been sent', false);
			} else {
				// Nothing was sent. Count it as a try, or a job that kills
				// its sender every time would be taken again forever.
				$this->fail($sId, 'The sending was interrupted before the message was sent', true);
			}
		}
		// Half written jobs
		foreach (\glob($this->sBase . '/jobs/.tmp-*', \GLOB_ONLYDIR) ?: [] as $sDir) {
			if (\filemtime($sDir) + static::STALE < \time()) {
				static::removeDir($sDir);
			}
		}
	}

	/**
	 * @return resource|null the lock of the cron run, null when another run holds it
	 */
	public function lock()
	{
		$rLock = \fopen($this->sBase . '/cron.lock', 'c');
		if ($rLock && \flock($rLock, \LOCK_EX | \LOCK_NB)) {
			return $rLock;
		}
		$rLock && \fclose($rLock);
		return null;
	}
}
