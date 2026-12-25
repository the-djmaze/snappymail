<?php

declare(strict_types=1);

namespace Plugins\AiSuite;

/**
 * Recursive section splitter, token budget manager, and reverse-chronological
 * thread budgeter for long emails and multi-message threads (Sec 5 & 8.3).
 */
final class Chunker
{
	private const SEPARATORS = [
		"\n\n---\n\n",
		"\n\n",
		"\n",
		'. ',
		' ',
		'',
	];

	public static function estimateTokens(string $sText): int
	{
		$iLen = \mb_strlen($sText, 'UTF-8');
		return $iLen > 0 ? (int) \ceil($iLen / 4) : 0;
	}

	/**
	 * Reverse-chronologically selects thread message blocks within the token budget
	 * so recent replies are always preserved while older history trims first.
	 *
	 * @param string[] $aOrderedParts Oldest-to-newest formatted message parts
	 * @return array{parts: string[], truncated: bool, included_count: int, total_count: int}
	 */
	public static function budgetThreadParts(array $aOrderedParts, int $iContextWindowTokens = 8192, int $iReservedTokens = 1800): array
	{
		$iTotal = \count($aOrderedParts);
		$iBudget = \max(500, $iContextWindowTokens - $iReservedTokens);
		$aSelectedRev = [];
		$iUsed = 0;
		$bTruncated = false;

		for ($i = $iTotal - 1; $i >= 0; $i--) {
			$sPart = \trim((string) $aOrderedParts[$i]);
			if ('' === $sPart) {
				continue;
			}
			$iTokens = self::estimateTokens($sPart) + 8;
			if ($iUsed + $iTokens <= $iBudget) {
				$aSelectedRev[] = $sPart;
				$iUsed += $iTokens;
			} else {
				if (empty($aSelectedRev)) {
					// Keep head+tail slice of the single latest message if it exceeds the full budget
					$aPrepared = self::prepareForContextWindow($sPart, $iContextWindowTokens, $iReservedTokens, 1);
					if (!empty($aPrepared['chunks'])) {
						$aSelectedRev[] = $aPrepared['chunks'][0];
					}
				}
				$bTruncated = true;
				break;
			}
		}

		$aParts = \array_reverse($aSelectedRev);
		return [
			'parts' => $aParts,
			'truncated' => $bTruncated || (\count($aParts) < $iTotal && $iTotal > 0),
			'included_count' => \count($aParts),
			'total_count' => $iTotal,
		];
	}

	/**
	 * Recursively splits text into chunks respecting the token limit.
	 *
	 * @return string[]
	 */
	public static function splitRecursive(string $sText, int $iMaxTokens, int $iOverlapTokens = 40): array
	{
		$sText = \trim($sText);
		if ('' === $sText) {
			return [];
		}

		$iMaxTokens = \max(100, $iMaxTokens);
		$iOverlapTokens = \max(0, \min((int) \floor($iMaxTokens / 4), $iOverlapTokens));

		if (self::estimateTokens($sText) <= $iMaxTokens) {
			return [$sText];
		}

		return self::splitWithSeparators($sText, $iMaxTokens, $iOverlapTokens, 0);
	}

	/**
	 * @return array{chunks: string[], truncated: bool, total_chunks: int, estimated_tokens: int}
	 */
	public static function prepareForContextWindow(
		string $sText,
		int $iContextWindowTokens = 8192,
		int $iReservedTokens = 1600,
		int $iMaxChunks = 4
	): array
	{
		$iEstimatedTokens = self::estimateTokens($sText);
		$iChunkBudget = \max(400, $iContextWindowTokens - $iReservedTokens);
		$aChunks = self::splitRecursive($sText, $iChunkBudget, 40);
		$iTotal = \count($aChunks);
		$bTruncated = false;

		if ($iTotal > $iMaxChunks && $iMaxChunks >= 2) {
			$iHead = (int) \ceil($iMaxChunks / 2);
			$iTail = $iMaxChunks - $iHead;
			$aChunks = \array_merge(
				\array_slice($aChunks, 0, $iHead),
				\array_slice($aChunks, -$iTail)
			);
			$bTruncated = true;
		} elseif ($iTotal > $iMaxChunks && 1 === $iMaxChunks) {
			$aChunks = [$aChunks[0]];
			$bTruncated = true;
		}

		return [
			'chunks' => $aChunks,
			'truncated' => $bTruncated,
			'total_chunks' => $iTotal,
			'estimated_tokens' => $iEstimatedTokens,
		];
	}

	private static function splitWithSeparators(string $sText, int $iMaxTokens, int $iOverlapTokens, int $iDepth): array
	{
		if (self::estimateTokens($sText) <= $iMaxTokens) {
			return [\trim($sText)];
		}

		if ($iDepth >= \count(self::SEPARATORS) - 1) {
			return self::splitByCharWindow($sText, $iMaxTokens, $iOverlapTokens);
		}

		$sSep = self::SEPARATORS[$iDepth];
		if ('' === $sSep || !\str_contains($sText, $sSep)) {
			return self::splitWithSeparators($sText, $iMaxTokens, $iOverlapTokens, $iDepth + 1);
		}

		$aRawParts = \explode($sSep, $sText);
		$aPieces = [];
		$sCurrent = '';

		foreach ($aRawParts as $sPart) {
			$sPart = \trim($sPart);
			if ('' === $sPart) {
				continue;
			}

			if (self::estimateTokens($sPart) > $iMaxTokens) {
				if ('' !== $sCurrent) {
					$aPieces[] = $sCurrent;
					$sCurrent = '';
				}
				foreach (self::splitWithSeparators($sPart, $iMaxTokens, $iOverlapTokens, $iDepth + 1) as $sSub) {
					$aPieces[] = $sSub;
				}
				continue;
			}

			$sCandidate = '' === $sCurrent ? $sPart : $sCurrent . $sSep . $sPart;
			if (self::estimateTokens($sCandidate) <= $iMaxTokens) {
				$sCurrent = $sCandidate;
			} else {
				if ('' !== $sCurrent) {
					$aPieces[] = $sCurrent;
				}
				$sCurrent = $sPart;
			}
		}

		if ('' !== $sCurrent) {
			$aPieces[] = $sCurrent;
		}

		return \count($aPieces) ? $aPieces : self::splitByCharWindow($sText, $iMaxTokens, $iOverlapTokens);
	}

	private static function splitByCharWindow(string $sText, int $iMaxTokens, int $iOverlapTokens): array
	{
		$iMaxChars = \max(200, $iMaxTokens * 4);
		$iOverlapChars = \min((int) \floor($iMaxChars / 4), $iOverlapTokens * 4);
		$iStep = \max(100, $iMaxChars - $iOverlapChars);
		$iLen = \mb_strlen($sText, 'UTF-8');

		$aChunks = [];
		for ($iOffset = 0; $iOffset < $iLen; $iOffset += $iStep) {
			$sSlice = \trim(\mb_substr($sText, $iOffset, $iMaxChars, 'UTF-8'));
			if ('' !== $sSlice) {
				$aChunks[] = $sSlice;
			}
			if ($iOffset + $iMaxChars >= $iLen) {
				break;
			}
		}
		return $aChunks;
	}
}
