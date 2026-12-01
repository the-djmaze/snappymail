<?php

namespace SnappyMail\PGP;

class Signature extends Armored
{
	public static function validate(string $value): bool
	{
		$value = \trim($value);
		return \str_starts_with($value, '-----BEGIN PGP SIGNATURE-----')
			&& \str_ends_with($value, '-----END PGP SIGNATURE-----');
	}

	/**
	 * Taken from Tachyon
	 * https://github.com/kimusan/Tachyon/blob/master/tachyon/v/0.0.0/app/libraries/tachyon_util/releasesignature.php
	 */
	public function info(): array
	{
		$sBin = $this->dearmor();

		$c = \ord($sBin[0]);
		if (!($c & 0x80)) {
			throw new \Exception('Package signature is not an OpenPGP packet');
		}
		$i = 1;
		if ($c & 0x40) {
			$iTag = $c & 0x3F;
			$l = \ord($sBin[$i++] ?? "\0");
			if (192 <= $l && 224 > $l) {
				$l = (($l - 192) << 8) + \ord($sBin[$i++] ?? "\0") + 192;
			} else if (255 === $l) {
				$l = \unpack('N', \substr($sBin, $i, 4))[1];
				$i += 4;
			} else if (224 <= $l) {
				throw new \Exception('Package signature uses partial lengths');
			}
		} else {
			$iTag = ($c >> 2) & 0x0F;
			$n = [1, 2, 4, 0][$c & 3];
			if (!$n) {
				throw new \Exception('Package signature has an indeterminate length');
			}
			$l = 1 === $n ? \ord($sBin[$i] ?? "\0") : \unpack(2 === $n ? 'n' : 'N', \str_pad(\substr($sBin, $i, $n), $n, "\0"))[1];
			$i += $n;
		}
		$p = \substr($sBin, $i, $l);
		if (2 !== $iTag || \strlen($p) !== $l || 10 > $l) {
			throw new \Exception('Package signature is not a signature packet');
		}

		// version 4, binary document, EdDSA (22), SHA-256 (8) or SHA-512 (10)
		$aHash = [8 => 'sha256', 10 => 'sha512'];
		if ("\x04\x00\x16" !== \substr($p, 0, 3) || !isset($aHash[\ord($p[3])])) {
			throw new \Exception('Package signature is of an unsupported kind');
		}
		$o = 4;

		$iLength = \unpack('n', \substr($p, $o, 2))[1];
		$sHashed = \substr($p, $o + 2, $iLength);
		$o += 2 + $iLength;

		$iLength = \unpack('n', \substr($p, $o, 2))[1];
		$sUnhashed = \substr($p, $o + 2, $iLength);
		$o += 2 + $iLength;

		$sLeft16 = \substr($p, $o, 2);
		$o += 2;

		// r and s, each an MPI of at most 256 bits, left-padded to 32 bytes
		$sRS = '';
		for ($k = 0; 2 > $k; ++$k) {
			$iBits = \unpack('n', \str_pad(\substr($p, $o, 2), 2, "\0"))[1];
			$o += 2;
			$iBytes = ($iBits + 7) >> 3;
			if (32 < $iBytes || $o + $iBytes > $l) {
				throw new \Exception('Package signature is malformed');
			}
			$sRS .= \str_pad(\substr($p, $o, $iBytes), 32, "\0", STR_PAD_LEFT);
			$o += $iBytes;
		}

		// The issuer may be in either area; only the hashed one is signed, but
		// it only picks which trusted key to try, so either is fine
		$sFpr = $sKeyId = '';
		foreach ([$sHashed, $sUnhashed] as $sArea) {
			for ($j = 0, $n = \strlen($sArea); $j < $n;) {
				$sl = \ord($sArea[$j++]);
				if (192 <= $sl && 255 > $sl) {
					$sl = (($sl - 192) << 8) + \ord($sArea[$j++] ?? "\0") + 192;
				} else if (255 === $sl) {
					$sl = \unpack('N', \str_pad(\substr($sArea, $j, 4), 4, "\0"))[1];
					$j += 4;
				}
				$iType = \ord($sArea[$j] ?? "\0") & 0x7F;
				$sData = \substr($sArea, $j + 1, $sl - 1);
				if (33 === $iType && 21 === \strlen($sData) && "\x04" === $sData[0]) {
					$sFpr = $sFpr ?: \strtoupper(\bin2hex(\substr($sData, 1)));
				} else if (16 === $iType && 8 === \strlen($sData)) {
					$sKeyId = $sKeyId ?: \strtoupper(\bin2hex($sData));
				}
				$j += \max(1, $sl);
			}
		}

		return [
			'version'        => \ord($p[0]),
			'signature_type' => \ord($p[1]),
			'key_algorithm'  => 'EdDSA', // 22 = \ord($p[2])
			'hash_algorithm' => $aHash[\ord($p[3])],
			'hashed' => \substr($p, 0, 6) . $sHashed,
			'hash_head' => $sLeft16,
			'rs' => $sRS,
			'fingerprint' => $sFpr,
			'keyid' => $sKeyId ?: \substr($sFpr, -16)
		];
	}
}
