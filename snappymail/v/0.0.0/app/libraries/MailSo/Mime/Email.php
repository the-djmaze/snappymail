<?php

/*
 * This file is part of MailSo.
 *
 * (c) 2014 Usenko Timur
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace MailSo\Mime;

use MailSo\Base\Utils;
use MailSo\Mime\Enumerations\DkimStatus;

/**
 * @category MailSo
 * @package Mime
 */
class Email implements \JsonSerializable
{
	/**
	 * display-name https://datatracker.ietf.org/doc/html/rfc2822#section-3.4
	 */
	private string $sDisplayName;

	/**
	 * addr-spec https://datatracker.ietf.org/doc/html/rfc2822#section-3.4.1
	 */
	private string $sEmail;

	private DkimStatus $eDkimStatus = DkimStatus::NONE;

	/**
	 * @throws \ValueError
	 */
	function __construct(string $sEmail, string $sDisplayName = '')
	{
		if (!\strlen(\trim($sEmail)) && !\strlen(\trim($sDisplayName))) {
			throw new \ValueError;
		}

		$this->sEmail = \SnappyMail\IDN::emailToAscii(Utils::Trim($sEmail));

		$this->sDisplayName = Utils::Trim($sDisplayName);
	}

	/**
	 * @throws \ValueError
	 */
	public static function Parse(string $sEmailAddress): self
	{
		$sPhrase = '';
		// the phrase without quoted-strings, to look for a bare address in
		$sBare = '';
		$aAddresses = [];
		$iLen = \strlen($sEmailAddress);
		for ($i = 0; $i < $iLen; ++$i) {
			$sChar = $sEmailAddress[$i];
			if ('"' === $sChar) {
				// quoted-string: name text, never an address
				for (++$i; $i < $iLen && '"' !== $sEmailAddress[$i]; ++$i) {
					if ('\\' === $sEmailAddress[$i]) {
						++$i;
					}
					$sPhrase .= $sEmailAddress[$i] ?? '';
				}
				$sBare .= ' ';
			} else if ('(' === $sChar) {
				// comment, dropped
				for ($iDepth = 1, ++$i; $i < $iLen && $iDepth; ++$i) {
					$sChar = $sEmailAddress[$i];
					if ('\\' === $sChar) {
						++$i;
					} else if ('(' === $sChar) {
						++$iDepth;
					} else if (')' === $sChar) {
						--$iDepth;
					}
				}
				--$i;
				$sPhrase .= ' ';
				$sBare .= ' ';
			} else if ('<' === $sChar) {
				$iEnd = \strpos($sEmailAddress, '>', $i);
				$iEnd = false === $iEnd ? $iLen : $iEnd;
				$aAddresses[] = \substr($sEmailAddress, $i + 1, $iEnd - $i - 1);
				$i = $iEnd;
				$sPhrase .= ' ';
				$sBare .= ' ';
			} else {
				if ('\\' === $sChar) {
					$sChar = $sEmailAddress[++$i] ?? '';
				}
				$sPhrase .= $sChar;
				$sBare .= $sChar;
			}
		}

		$sEmail = '';
		if (1 === \count($aAddresses)) {
			$sEmail = $aAddresses[0];
		} else if (!$aAddresses) {
			// No angle-addr: the first word outside quotes that looks like an
			// address, as in "john@example.com" or a sloppy "John john@example.com"
			foreach (\preg_split('/\s+/', $sBare, -1, \PREG_SPLIT_NO_EMPTY) as $sWord) {
				$sWord = \ltrim($sWord, '@');
				$iAt = \strpos($sWord, '@');
				if ($iAt && $iAt < \strlen($sWord) - 1) {
					$sEmail = $sWord;
					$iPos = \strpos($sPhrase, $sWord);
					$sPhrase = \substr_replace($sPhrase, '', $iPos, \strlen($sWord));
					break;
				}
			}
		}

		$sEmail = \rtrim(\trim(\trim($sEmail), '<>'), '.');
		$sName = \trim(\preg_replace('/\s+/', ' ', $sPhrase));
		$sName = \trim(Utils::DecodeHeaderValue($sName));
		$sName = \trim($sName, '"\'');

		return new self($sEmail, $sName);
	}

	public function GetEmail(bool $bUtf8 = false): string
	{
		return $this->sEmail;
	}

	public function GetEmailUtf8(): string
	{
		return \SnappyMail\IDN::emailToUtf8($this->sEmail);
	}

	public function GetDisplayName(): string
	{
		return $this->sDisplayName;
	}

	public function getLocalPart(): string
	{
		return Utils::getEmailAddressLocalPart($this->sEmail);
	}

	public function GetDomain(): string
	{
		return Utils::getEmailAddressDomain($this->GetEmail());
	}

	public function GetDomainUtf8(): string
	{
		return Utils::getEmailAddressDomain($this->GetEmailUtf8());
	}

	public function SetDkimStatus(string $sDkimStatus): void
	{
		$this->eDkimStatus = DkimStatus::tryFrom(\strtolower(\trim($sDkimStatus))) ?? DkimStatus::NONE;
	}

	public function ToString(bool $bConvertSpecialsName = false, bool $bUtf8 = false): string
	{
		$sReturn = '';
		if (\strlen($this->sEmail)) {
			$sReturn = $bUtf8 ? $this->GetEmailUtf8() : $this->GetEmail();
			$sDisplayName = $this->sDisplayName;
			if (\strlen($sDisplayName)) {
				$sDisplayName = \str_replace('"', '\"', $sDisplayName);
				if ($bConvertSpecialsName) {
					$sDisplayName = Utils::EncodeHeaderValue($sDisplayName);
				}
				$sReturn = '"'.$sDisplayName.'" <'.$sReturn.'>';
			}
		}
		return $sReturn;
	}

	public function __toString(): string
	{
		return $this->ToString();
	}

//	public function jsonSerialize(): array
	public function jsonSerialize(): mixed
	{
		return array(
			'@Object' => 'Object/Email',
			'name' => Utils::Utf8Clear($this->sDisplayName),
			'email' => Utils::Utf8Clear(\SnappyMail\IDN::emailToDisplay($this->sEmail)),
//			'email_utf8' => Utils::Utf8Clear($this->GetEmailUtf8()),
			'dkimStatus' => $this->eDkimStatus->value
		);
	}
}
