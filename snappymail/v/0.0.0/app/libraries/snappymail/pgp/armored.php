<?php

namespace SnappyMail\PGP;

abstract class Armored
{
	protected string $value;
	protected string $unarmored = '';

	function __construct(string $value)
	{
		$value = \trim($value);
		if (!static::validate($value)) {
			throw new \ValueError('Not PGP armored data');
		}
		$this->value = $value;
	}

	function __toString()
	{
		return $this->value;
	}

	abstract public static function validate(string $value): bool;

	public function dearmor(): string
	{
		if ($this->unarmored) {
			return $this->unarmored;
		}
		$value = \trim(\preg_replace('/-----[A-Z ]+-----/', '', $this->value));
		$result = '';
		$crc24 = '';
		foreach (\preg_split('/\R/', $value) as $sLine) {
			$sLine = \trim($sLine);
			// CRC-24 checksum
			if ('=' === $sLine[0]) {
				$crc24 = \substr($sLine, 1);
				continue;
			}
			// Armor headers ("Comment: ...") are not data
			if ('' === $sLine || \str_contains($sLine, ': ')) {
				continue;
			}
			$result .= $sLine;
		}
		$result = \base64_decode($result, true);
		if (false === $result || '' === $result) {
			throw new \Exception('PGP dearmor failed');
		}
		if ($crc24) {
			$int = self::crc24($result);
			if (\base64_encode(\substr(\pack("N", $int), -3)) !== $crc24) {
				throw new \Exception('PGP CRC failed');
			}
		}
		$this->unarmored = $result;
		return $result;
	}

	// https://www.rfc-editor.org/info/rfc9580/#section-6.1
	private const CRC24_POLY = 0x864CFB;
	public static function crc24(string $data): int
	{
		$crc = 0xB704CE;
		$length = \strlen($data);
		for ($i = 0; $i < $length; ++$i) {
			$crc ^= (\ord($data[$i]) << 16);
			for ($bit = 0; $bit < 8; $bit++) {
				$crc <<= 1;
				if ($crc & 0x1000000) {
					$crc ^= self::CRC24_POLY;
				}
			}
		}
		return $crc & 0xFFFFFF;
	}
}
