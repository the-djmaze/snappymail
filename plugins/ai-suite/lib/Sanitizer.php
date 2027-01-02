<?php

declare(strict_types=1);

namespace Plugins\AiSuite;

/**
 * Sanitizes email content, scrubs PII with reversible per-request placeholder maps,
 * re-hydrates entities upon client receipt, and enforces XML prompt-injection delimiters.
 */
final class Sanitizer
{
	/**
	 * Converts HTML email content into clean readable plain text.
	 */
	public static function htmlToText(string $sHtml): string
	{
		if ('' === \trim($sHtml)) {
			return '';
		}

		$sClean = \preg_replace('#<!--[\s\S]*?-->#u', ' ', $sHtml) ?? $sHtml;
		$sClean = \preg_replace('#<(script|style|head|noscript|svg|title)\b[^>]*>[\s\S]*?</\1>#iu', ' ', $sClean) ?? $sClean;
		$sClean = \preg_replace('#<([a-z0-9]+)\b[^>]*style\s*=\s*["\'][^"\']*(display\s*:\s*none|visibility\s*:\s*hidden)[^"\']*["\'][^>]*>[\s\S]*?</\1>#iu', ' ', $sClean) ?? $sClean;

		$sClean = \preg_replace('#<br\s*/?>#iu', "\n", $sClean) ?? $sClean;
		$sClean = \preg_replace('#</(p|div|li|tr|h[1-6]|blockquote|section|article|header|footer|table)>#iu', "\n", $sClean) ?? $sClean;
		$sClean = \preg_replace('#<(li|tr)\b[^>]*>#iu', "\n• ", $sClean) ?? $sClean;
		$sClean = \preg_replace('#<(td|th)\b[^>]*>#iu', ' ', $sClean) ?? $sClean;

		$sClean = \strip_tags($sClean);
		$sClean = \html_entity_decode($sClean, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

		return self::normalizeWhitespace($sClean);
	}

	/**
	 * Normalizes whitespace and removes zero-width / control characters.
	 */
	public static function normalizeWhitespace(string $sText): string
	{
		$sText = \preg_replace('/[\x{200B}-\x{200D}\x{FEFF}\x{00AD}]/u', '', $sText) ?? $sText;
		$sText = \str_replace(["\r\n", "\r"], "\n", $sText);
		$sText = \preg_replace("/[ \t]+\n/u", "\n", $sText) ?? $sText;
		$sText = \preg_replace("/\n{3,}/u", "\n\n", $sText) ?? $sText;
		$sText = \preg_replace('/[ \t]{2,}/u', ' ', $sText) ?? $sText;
		return \trim($sText);
	}

	/**
	 * Wraps untrusted email or thread content in strict XML delimiters while neutralizing
	 * any matching closing/opening tags inside the untrusted body (Section 8.3.1).
	 */
	public static function wrapUntrustedXml(string $sTag, string $sContent): string
	{
		$sSafeTag = \preg_replace('/[^a-zA-Z0-9_-]/', '', $sTag) ?: 'email_content';
		$sEscaped = \preg_replace('#<\s*(/?)\s*' . \preg_quote($sSafeTag, '#') . '\b[^>]*>#i', '[$1' . $sSafeTag . ']', $sContent) ?? $sContent;
		return "<{$sSafeTag}>\n" . $sEscaped . "\n</{$sSafeTag}>";
	}

	/**
	 * Scrubs PII using unique indexed placeholders ([EMAIL_1], [PHONE_1], [NAME_1], ...)
	 * and builds a short-lived in-memory re-hydration map for restoring non-secret
	 * entities (emails, names, phones) in generated drafts/summaries (AC-8 / Sec 8.2).
	 *
	 * @param array{
	 *   enabled?: bool,
	 *   scrub_emails?: bool,
	 *   scrub_names?: bool,
	 *   known_names?: string[],
	 *   seed_map?: array<string, string>
	 * } $aOptions
	 * @return array{
	 *   text: string,
	 *   map: array<string, string>,
	 *   redactions: array<string, int>,
	 *   total_redactions: int,
	 *   masked_entities: array<int, array{placeholder: string, type: string}>
	 * }
	 */
	public static function scrubPiiWithMap(string $sText, array $aOptions = []): array
	{
		$bEnabled = $aOptions['enabled'] ?? true;
		$bScrubEmails = $aOptions['scrub_emails'] ?? true;
		$bScrubNames = $aOptions['scrub_names'] ?? false;
		$aKnownNames = \is_array($aOptions['known_names'] ?? null) ? $aOptions['known_names'] : [];

		$aCounts = [
			'secret' => 0,
			'ssn' => 0,
			'card' => 0,
			'iban' => 0,
			'phone' => 0,
			'ip' => 0,
			'email' => 0,
			'name' => 0,
			'url_token' => 0,
		];

		$aMap = \is_array($aOptions['seed_map'] ?? null) ? $aOptions['seed_map'] : [];
		$aReverseMap = [];
		foreach ($aMap as $sPlaceholder => $sOrig) {
			$aReverseMap[\strtolower((string) $sOrig)] = (string) $sPlaceholder;
		}
		$aMaskedEntities = [];

		$fnRegister = static function (string $sType, string $sPrefix, string $sOriginal, bool $bRehydrate) use (&$aCounts, &$aMap, &$aReverseMap, &$aMaskedEntities): string {
			$sKey = $sType . ':' . \strtolower($sOriginal);
			if (isset($aReverseMap[$sKey])) {
				$sPlaceholder = $aReverseMap[$sKey];
			} else {
				$iIndex = 1;
				while (isset($aMap['[' . $sPrefix . '_' . $iIndex . ']'])) {
					$iIndex++;
				}
				$sPlaceholder = '[' . $sPrefix . '_' . $iIndex . ']';
				$aReverseMap[$sKey] = $sPlaceholder;
				$aMaskedEntities[] = ['placeholder' => $sPlaceholder, 'type' => $sType];
				if ($bRehydrate) {
					$aMap[$sPlaceholder] = $sOriginal;
				}
			}
			$aCounts[$sType]++;
			return $sPlaceholder;
		};

		$sOut = self::normalizeWhitespace($sText);
		if (!$bEnabled || '' === $sOut) {
			return [
				'text' => $sOut,
				'map' => $aMap,
				'redactions' => $aCounts,
				'total_redactions' => 0,
				'masked_entities' => [],
			];
		}

		// 1. Secrets / Bearer tokens / JWTs / API keys (never re-hydrated)
		$aSecretPatterns = [
			'/\bBearer\s+[A-Za-z0-9\-._~+\/]+=*\b/i',
			'/\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b/',
			'/\b(?:sk-(?:proj-|ant-)?[A-Za-z0-9_-]{16,}|AIza[0-9A-Za-z\-_]{25,}|ghp_[A-Za-z0-9]{20,}|AKIA[0-9A-Z]{16})\b/',
		];
		foreach ($aSecretPatterns as $sPattern) {
			$sOut = \preg_replace_callback($sPattern, static function () use (&$aCounts, &$aMaskedEntities): string {
				$aCounts['secret']++;
				$aMaskedEntities[] = ['placeholder' => '[REDACTED_SECRET]', 'type' => 'secret'];
				return '[REDACTED_SECRET]';
			}, $sOut) ?? $sOut;
		}

		// 2. Strip sensitive/tracking query params from URLs
		$sOut = \preg_replace_callback(
			'#(https?://[^\s<>"\'\)]+)#i',
			static function (array $aMatch) use (&$aCounts, &$aMaskedEntities): string {
				$sUrl = $aMatch[1];
				$iPos = \strpos($sUrl, '?');
				if (false === $iPos) {
					return $sUrl;
				}
				$sBase = \substr($sUrl, 0, $iPos);
				$sQuery = \substr($sUrl, $iPos + 1);
				if (\preg_match('/(?:token|auth|key|secret|sig|session|code|pwd|pass|utm_|fbclid|gclid)=/i', $sQuery)) {
					$aCounts['url_token']++;
					$aMaskedEntities[] = ['placeholder' => '[REDACTED_PARAMS]', 'type' => 'url_token'];
					return $sBase . '?[REDACTED_PARAMS]';
				}
				return $sUrl;
			},
			$sOut
		) ?? $sOut;

		// 3. US Social Security Numbers
		$sOut = \preg_replace_callback(
			'/\b(?!000|666|9\d{2})\d{3}-(?!00)\d{2}-(?!0000)\d{4}\b/',
			static function (array $aMatch) use ($fnRegister): string {
				return $fnRegister('ssn', 'SSN', $aMatch[0], false);
			},
			$sOut
		) ?? $sOut;

		// 4. Credit/debit cards (Luhn verified)
		$sOut = \preg_replace_callback(
			'/\b(?:\d[ -]*?){13,19}\b/',
			static function (array $aMatch) use ($fnRegister): string {
				$sDigits = \preg_replace('/\D/', '', $aMatch[0]) ?? '';
				if (\strlen($sDigits) >= 13 && \strlen($sDigits) <= 19 && self::passesLuhn($sDigits)) {
					return $fnRegister('card', 'CARD', $aMatch[0], false);
				}
				return $aMatch[0];
			},
			$sOut
		) ?? $sOut;

		// 5. IBANs
		$sOut = \preg_replace_callback(
			'/\b[A-Z]{2}\d{2}[A-Z0-9]{11,30}\b/',
			static function (array $aMatch) use ($fnRegister): string {
				return $fnRegister('iban', 'IBAN', $aMatch[0], false);
			},
			$sOut
		) ?? $sOut;

		// 6. IPv4 addresses
		$sOut = \preg_replace_callback(
			'/(?<![\w.])(?:(?:25[0-5]|2[0-4]\d|[01]?\d\d?)\.){3}(?:25[0-5]|2[0-4]\d|[01]?\d\d?)(?![\w.])/',
			static function (array $aMatch) use ($fnRegister): string {
				return $fnRegister('ip', 'IP', $aMatch[0], true);
			},
			$sOut
		) ?? $sOut;

		// 7. Phone numbers (re-hydrated into drafts)
		$sOut = \preg_replace_callback(
			'/(?<!\d)(?:\+\d{1,3}[\s.-]?)?(?:\(\d{2,4}\)[\s.-]?|\d{3}[\s.-])\d{3,4}[\s.-]\d{4}(?!\d)/',
			static function (array $aMatch) use ($fnRegister): string {
				if (\preg_match('/^\d{4}-\d{2}-\d{2}$/', \trim($aMatch[0]))) {
					return $aMatch[0];
				}
				return $fnRegister('phone', 'PHONE', $aMatch[0], true);
			},
			$sOut
		) ?? $sOut;

		// 8. Email addresses (unique [EMAIL_1] placeholders, re-hydrated in memory)
		if ($bScrubEmails) {
			$sOut = \preg_replace_callback(
				'/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i',
				static function (array $aMatch) use ($fnRegister): string {
					return $fnRegister('email', 'EMAIL', $aMatch[0], true);
				},
				$sOut
			) ?? $sOut;
		}

		// 9. Optional known participant names (re-hydrated in memory)
		if ($bScrubNames && !empty($aKnownNames)) {
			\usort($aKnownNames, static fn (string $a, string $b): int => \mb_strlen($b, 'UTF-8') <=> \mb_strlen($a, 'UTF-8'));
			foreach ($aKnownNames as $sName) {
				$sName = \trim($sName);
				if (\mb_strlen($sName, 'UTF-8') < 3) {
					continue;
				}
				$sOut = \preg_replace_callback(
					'/(?<![\p{L}\p{N}_])' . \preg_quote($sName, '/') . '(?![\p{L}\p{N}_])/u',
					static function (array $aMatch) use ($fnRegister): string {
						return $fnRegister('name', 'NAME', $aMatch[0], true);
					},
					$sOut
				) ?? $sOut;
			}
		}

		$iTotal = \array_sum($aCounts);

		return [
			'text' => $sOut,
			'map' => $aMap,
			'redactions' => $aCounts,
			'total_redactions' => $iTotal,
			'masked_entities' => \array_slice($aMaskedEntities, 0, 20),
		];
	}

	/**
	 * Restores masked placeholders ([EMAIL_1], [PHONE_1], [NAME_1], ...) using
	 * the short-lived per-request in-memory map, tracking which values were restored.
	 *
	 * @return array{text: string, rehydrated_values: string[]}
	 */
	public static function rehydrateText(string $sText, array $aMap): array
	{
		if ('' === $sText || empty($aMap)) {
			return ['text' => $sText, 'rehydrated_values' => []];
		}

		$aRestoredValues = [];
		$sResult = $sText;
		foreach ($aMap as $sPlaceholder => $sOriginal) {
			if (\str_contains($sResult, $sPlaceholder)) {
				$sResult = \str_replace($sPlaceholder, $sOriginal, $sResult);
				$aRestoredValues[] = $sOriginal;
			}
		}

		return [
			'text' => $sResult,
			'rehydrated_values' => \array_values(\array_unique($aRestoredValues)),
		];
	}

	/**
	 * Recursively re-hydrates string fields inside a structured summary/response array.
	 */
	public static function rehydrateRecursive(mixed $mData, array $aMap, array &$aRestoredValues = []): mixed
	{
		if (empty($aMap)) {
			return $mData;
		}
		if (\is_string($mData)) {
			$aRes = self::rehydrateText($mData, $aMap);
			foreach ($aRes['rehydrated_values'] as $sVal) {
				$aRestoredValues[] = $sVal;
			}
			return $aRes['text'];
		}
		if (\is_array($mData)) {
			$aOut = [];
			foreach ($mData as $mKey => $mVal) {
				$aOut[$mKey] = self::rehydrateRecursive($mVal, $aMap, $aRestoredValues);
			}
			return $aOut;
		}
		return $mData;
	}

	/**
	 * Backward-compatible PII scrubber wrapper.
	 *
	 * @return array{text: string, redactions: array<string, int>, total_redactions: int}
	 */
	public static function scrubPii(string $sText, array $aOptions = []): array
	{
		$aRes = self::scrubPiiWithMap($sText, $aOptions);
		return [
			'text' => $aRes['text'],
			'redactions' => $aRes['redactions'],
			'total_redactions' => $aRes['total_redactions'],
		];
	}

	/**
	 * Builds sanitized plain text from a SnappyMail Message model (attachments excluded by default).
	 */
	public static function extractMessageText(\MailSo\Mail\Message $oMessage): string
	{
		$sPlain = \trim((string) $oMessage->sPlain);
		$sHtml = \trim((string) $oMessage->sHtml);

		if ('' !== $sPlain && ('' === $sHtml || \mb_strlen($sPlain, 'UTF-8') >= 40)) {
			return self::normalizeWhitespace($sPlain);
		}
		if ('' !== $sHtml) {
			$sFromHtml = self::htmlToText($sHtml);
			if ('' !== $sFromHtml) {
				return $sFromHtml;
			}
		}
		return self::normalizeWhitespace($sPlain);
	}

	private static function passesLuhn(string $sDigits): bool
	{
		$iSum = 0;
		$bAlt = false;
		for ($i = \strlen($sDigits) - 1; $i >= 0; $i--) {
			$iDigit = (int) $sDigits[$i];
			if ($bAlt) {
				$iDigit *= 2;
				if ($iDigit > 9) {
					$iDigit -= 9;
				}
			}
			$iSum += $iDigit;
			$bAlt = !$bAlt;
		}
		return 0 === ($iSum % 10);
	}
}
