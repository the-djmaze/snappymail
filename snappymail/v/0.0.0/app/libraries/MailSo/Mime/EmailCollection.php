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

/**
 * @category MailSo
 * @package Mime
 */
class EmailCollection extends \MailSo\Base\Collection
{
	function __construct($mEmailAddresses = '')
	{
		if (\is_string($mEmailAddresses)) {
			parent::__construct();
			$this->parseEmailAddresses($mEmailAddresses);
		} else {
			parent::__construct($mEmailAddresses);
		}
	}

	public function append($oEmail, bool $bToTop = false): void
	{
		assert($oEmail instanceof Email);
		parent::append($oEmail, $bToTop);
	}

	public function Unique(): self
	{
		$aReturn = array();

		foreach ($this as $oEmail) {
			$sEmail = $oEmail->GetEmail();
			if (!isset($aReturn[$sEmail])) {
				$aReturn[$sEmail] = $oEmail;
			}
		}

		return new static($aReturn);
	}

	public function ToString(bool $bConvertSpecialsName = false, bool $bIdn = false): string
	{
		$aReturn = array();
		foreach ($this as $oEmail) {
			$aReturn[] = $oEmail->ToString($bConvertSpecialsName, $bIdn);
		}

		return \implode(', ', $aReturn);
	}

	public function __toString(): string
	{
		return $this->ToString();
	}

	private function parseEmailAddresses(string $sRawEmails): void
	{
		$iLen = \strlen($sRawEmails);
		$iStart = 0;
		$bInQuotes = false;
		$bInAngle = false;
		$iCommentDepth = 0;
		for ($i = 0; $i < $iLen; ++$i) {
			$sChar = $sRawEmails[$i];
			if ('\\' === $sChar && ($bInQuotes || $iCommentDepth)) {
				++$i;
			} else if ($bInQuotes) {
				$bInQuotes = '"' !== $sChar;
			} else if ('"' === $sChar) {
				$bInQuotes = true;
			} else if ($iCommentDepth) {
				if ('(' === $sChar) {
					++$iCommentDepth;
				} else if (')' === $sChar) {
					--$iCommentDepth;
				}
			} else if ($bInAngle) {
				$bInAngle = '>' !== $sChar;
			} else if ('(' === $sChar) {
				$iCommentDepth = 1;
			} else if ('<' === $sChar) {
				$bInAngle = true;
			} else if (',' === $sChar || ';' === $sChar) {
				$this->appendParsed(\substr($sRawEmails, $iStart, $i - $iStart));
				$iStart = $i + 1;
			}
		}
		// An unclosed quote, comment or angle-addr runs to the end.
		$this->appendParsed(\substr($sRawEmails, $iStart));
	}

	private function appendParsed(string $sEmail) : void
	{
		if (\strlen(\trim($sEmail))) {
			try {
				$this->append(Email::Parse($sEmail));
			} catch (\Throwable $oException) {
			}
			catch (\Throwable $oException) {}
		}
	}

//	public function jsonSerialize(): array
	public function jsonSerialize(): mixed
	{
		return $this->getArrayCopy();
//		return \array_slice($this->getArrayCopy(), 0, 100);
	}

}
