<?php

declare(strict_types=1);

namespace Plugins\AiSuite;

/**
 * Validates AI JSON outputs against the strict Summary and Draft schemas,
 * with deterministic fallback parsing on malformed JSON.
 */
final class SchemaValidator
{
	public const ALLOWED_CATEGORIES = [
		'business_conversation',
		'promotion',
		'invoice',
		'order',
		'personal',
		'newsletter',
		'security_alert',
		'support',
		'other',
	];

	public const ALLOWED_REFINEMENT_ACTIONS = [
		'none',
		'generate',
		'polish',
		'shorten',
		'expand',
		'more_formal',
		'more_casual',
		'fix_grammar',
	];

	private const CATEGORY_ALIASES = [
		'business' => 'business_conversation',
		'work' => 'business_conversation',
		'meeting' => 'business_conversation',
		'promo' => 'promotion',
		'marketing' => 'promotion',
		'advertisement' => 'promotion',
		'bill' => 'invoice',
		'billing' => 'invoice',
		'receipt' => 'invoice',
		'payment' => 'invoice',
		'purchase' => 'order',
		'shipping' => 'order',
		'delivery' => 'order',
		'social' => 'personal',
		'family' => 'personal',
		'digest' => 'newsletter',
		'alert' => 'security_alert',
		'security' => 'security_alert',
		'ticket' => 'support',
		'helpdesk' => 'support',
	];

	/**
	 * Summary JSON Schema (Section 3.4).
	 */
	public static function jsonSchema(): array
	{
		return [
			'type' => 'object',
			'additionalProperties' => false,
			'required' => ['category', 'confidence_score', 'key_takeaways', 'action_items', 'urgency'],
			'properties' => [
				'category' => [
					'type' => 'string',
					'enum' => self::ALLOWED_CATEGORIES,
				],
				'confidence_score' => [
					'type' => 'number',
					'minimum' => 0,
					'maximum' => 1,
				],
				'key_takeaways' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
				],
				'action_items' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'additionalProperties' => false,
						'required' => ['task', 'assignee', 'due_date'],
						'properties' => [
							'task' => ['type' => 'string'],
							'assignee' => ['type' => 'string'],
							'due_date' => ['type' => ['string', 'null']],
						],
					],
				],
				'urgency' => [
					'type' => 'object',
					'additionalProperties' => false,
					'required' => ['score', 'level', 'reason'],
					'properties' => [
						'score' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100],
						'level' => ['type' => 'string', 'enum' => ['low', 'medium', 'high', 'critical']],
						'reason' => ['type' => 'string'],
					],
				],
			],
		];
	}

	/**
	 * AI Drafts JSON Schema (Section 3.4 / Page 4-5).
	 */
	public static function draftJsonSchema(): array
	{
		return [
			'type' => 'object',
			'additionalProperties' => false,
			'required' => ['subject_suggestion', 'draft_body', 'refinement_action_applied', 'language_detected'],
			'properties' => [
				'subject_suggestion' => ['type' => 'string'],
				'draft_body' => ['type' => 'string'],
				'refinement_action_applied' => ['type' => 'string'],
				'language_detected' => ['type' => 'string'],
			],
		];
	}

	/**
	 * Parses provider response text into validated summary data or heuristic fallback.
	 *
	 * @return array{summary: array, schema_fallback: bool, validation_errors: string[]}
	 */
	public static function parseProviderResponse(string $sRawText, array $aEmailMeta = []): array
	{
		$mDecoded = self::decodeJsonBlock($sRawText);
		if (\is_array($mDecoded)) {
			$aValidation = self::validateAndNormalize($mDecoded, $aEmailMeta);
			if ($aValidation['valid']) {
				return [
					'summary' => $aValidation['data'],
					'schema_fallback' => false,
					'validation_errors' => [],
				];
			}
			$aErrors = $aValidation['errors'];
		} else {
			$aErrors = ['Response was not valid JSON'];
		}

		return [
			'summary' => self::fallbackFromText($sRawText, $aEmailMeta),
			'schema_fallback' => true,
			'validation_errors' => $aErrors,
		];
	}

	/**
	 * Parses provider response text into validated AI Draft contract fields.
	 *
	 * @return array{draft: array, schema_fallback: bool, validation_errors: string[]}
	 */
	public static function parseDraftResponse(string $sRawText, string $sCurrentSubject = '', string $sRequestedAction = 'generate'): array
	{
		$mDecoded = self::decodeJsonBlock($sRawText);
		if (\is_array($mDecoded) && isset($mDecoded['draft_body']) && \is_string($mDecoded['draft_body']) && '' !== \trim($mDecoded['draft_body'])) {
			$sSubj = isset($mDecoded['subject_suggestion']) && \is_string($mDecoded['subject_suggestion'])
				? \trim($mDecoded['subject_suggestion'])
				: \trim($sCurrentSubject);
			$sBody = \str_replace(["\r\n", "\r"], "\n", \trim($mDecoded['draft_body']));
			$sAction = isset($mDecoded['refinement_action_applied']) && \is_string($mDecoded['refinement_action_applied']) && '' !== \trim($mDecoded['refinement_action_applied'])
				? \strtolower(\trim($mDecoded['refinement_action_applied']))
				: $sRequestedAction;
			$sLang = isset($mDecoded['language_detected']) && \is_string($mDecoded['language_detected']) && '' !== \trim($mDecoded['language_detected'])
				? \strtolower(\substr(\trim($mDecoded['language_detected']), 0, 12))
				: 'en';

			return [
				'draft' => [
					'subject_suggestion' => $sSubj,
					'draft_body' => $sBody,
					'refinement_action_applied' => $sAction,
					'language_detected' => $sLang,
				],
				'schema_fallback' => false,
				'validation_errors' => [],
			];
		}

		// Plain-text fallback when model ignores JSON formatting
		$sClean = \trim(\preg_replace('/^```(?:[a-z]+)?\s*|\s*```$/m', '', $sRawText) ?? $sRawText);
		$sClean = \str_replace(["\r\n", "\r"], "\n", $sClean);
		$sSubj = \trim($sCurrentSubject);
		if (\preg_match('/^Subject\s*:\s*(.+)\n+/i', $sClean, $aMatch)) {
			$sSubj = \trim($aMatch[1]);
			$sClean = \trim(\substr($sClean, \strlen($aMatch[0])));
		}

		return [
			'draft' => [
				'subject_suggestion' => $sSubj,
				'draft_body' => $sClean,
				'refinement_action_applied' => $sRequestedAction,
				'language_detected' => 'en',
			],
			'schema_fallback' => true,
			'validation_errors' => ['Draft response was not valid JSON matching draft schema'],
		];
	}

	/**
	 * @return array{valid: bool, errors: string[], data: array}
	 */
	public static function validateAndNormalize(mixed $mData, array $aEmailMeta = []): array
	{
		$aErrors = [];
		if (!\is_array($mData)) {
			return ['valid' => false, 'errors' => ['Root payload must be an object'], 'data' => []];
		}

		if (!isset($mData['key_takeaways']) || !\is_array($mData['key_takeaways'])) {
			$aErrors[] = 'Missing or invalid key_takeaways array';
		}

		if (!empty($aErrors)) {
			return ['valid' => false, 'errors' => $aErrors, 'data' => []];
		}

		$sCategory = (isset($mData['category']) && \is_string($mData['category']) && '' !== \trim($mData['category']))
			? self::normalizeCategory((string) $mData['category'])
			: 'other';

		$fRawConfidence = 0.75;
		if (isset($mData['confidence_score']) && \is_numeric($mData['confidence_score'])) {
			$fRawConfidence = (float) $mData['confidence_score'];
			if ($fRawConfidence > 1.0 && $fRawConfidence <= 100.0) {
				$fRawConfidence /= 100.0;
			}
		}
		$fConfidence = \round(\max(0.0, \min(1.0, $fRawConfidence)), 2);

		$aTakeaways = [];
		foreach ($mData['key_takeaways'] as $mItem) {
			if (\is_array($mItem)) {
				$mItem = $mItem['text'] ?? ($mItem['point'] ?? ($mItem['summary'] ?? ''));
			}
			if (!\is_string($mItem)) {
				continue;
			}
			$sClean = \trim($mItem);
			if ('' !== $sClean) {
				$aTakeaways[] = $sClean;
			}
		}

		if (empty($aTakeaways)) {
			return ['valid' => false, 'errors' => ['key_takeaways array is empty'], 'data' => []];
		}

		$aActionItems = [];
		foreach ((\is_array($mData['action_items'] ?? null) ? $mData['action_items'] : []) as $mItem) {
			if (!\is_array($mItem) || !isset($mItem['task']) || !\is_string($mItem['task'])) {
				$aErrors[] = 'action_items entry missing task string';
				continue;
			}
			$sTask = \trim($mItem['task']);
			if ('' === $sTask) {
				continue;
			}
			$sAssignee = isset($mItem['assignee']) && \is_string($mItem['assignee']) && '' !== \trim($mItem['assignee'])
				? \trim($mItem['assignee'])
				: 'User';
			$sDueDate = null;
			if (isset($mItem['due_date']) && \is_string($mItem['due_date'])) {
				$sDueDate = self::normalizeDueDate($mItem['due_date']);
			}
			$aActionItems[] = [
				'task' => $sTask,
				'assignee' => $sAssignee,
				'due_date' => $sDueDate,
			];
		}

		if (!empty($aErrors)) {
			return ['valid' => false, 'errors' => $aErrors, 'data' => []];
		}

		$aUrgency = self::normalizeUrgency($mData['urgency'] ?? null, $aEmailMeta, $aActionItems);

		return [
			'valid' => true,
			'errors' => [],
			'data' => [
				'category' => $sCategory,
				'confidence_score' => $fConfidence,
				'key_takeaways' => $aTakeaways,
				'action_items' => $aActionItems,
				'urgency' => $aUrgency,
			],
		];
	}

	public static function computeHeuristicUrgency(
		string $sSubject,
		string $sBody,
		int $iHeaderPriority = 3,
		array $aActionItems = []
	): array
	{
		$iScore = 25;
		$aReasons = [];

		if ($iHeaderPriority <= 2) {
			$iScore += 25;
			$aReasons[] = 'High priority email header';
		}

		$sCombined = \strtolower($sSubject . "\n" . \substr($sBody, 0, 3000));
		$aHighPatterns = [
			'/\b(urgent|asap|immediately|action required|time[- ]sensitive|critical|overdue|final notice)\b/' => 25,
			'/\b(security alert|unauthorized|password reset|account suspended|verify your account)\b/' => 25,
			'/\b(deadline|due today|by end of day|eod|before tomorrow|expires today)\b/' => 20,
			'/\b(please review|please approve|please confirm|reminder)\b/' => 10,
		];

		foreach ($aHighPatterns as $sPattern => $iBoost) {
			if (\preg_match($sPattern, $sCombined, $aMatch)) {
				$iScore += $iBoost;
				$aReasons[] = 'Detected "' . $aMatch[1] . '"';
			}
		}

		if (!empty($aActionItems)) {
			$iScore += 10;
			foreach ($aActionItems as $aItem) {
				if (!empty($aItem['due_date'])) {
					$iTs = \strtotime((string) $aItem['due_date']);
					if (false !== $iTs && $iTs <= \time() + 3 * 86400) {
						$iScore += 15;
						$aReasons[] = 'Near-term due date (' . $aItem['due_date'] . ')';
						break;
					}
				}
			}
		}

		$iScore = \max(0, \min(100, $iScore));
		return [
			'score' => $iScore,
			'level' => self::scoreToLevel($iScore),
			'reason' => !empty($aReasons) ? \implode('; ', \array_unique($aReasons)) : 'Standard informational priority',
		];
	}

	public static function fallbackFromText(string $sRawText, array $aEmailMeta = []): array
	{
		$sNoThink = self::stripThinkTags($sRawText);
		$sClean = \trim(\preg_replace('/^```(?:json)?\s*|\s*```$/m', '', $sNoThink) ?? $sNoThink);
		$aLines = \preg_split('/\r?\n/', $sClean) ?: [];

		$aTakeaways = [];
		$aActionItems = [];
		$sInferredCategory = 'other';
		$fConfidence = 0.45;

		foreach ($aLines as $sLine) {
			$sLine = \trim($sLine);
			if ('' === $sLine) {
				continue;
			}
			if (\preg_match('/^category\s*:\s*([a-z0-9_\- ]+)/i', $sLine, $aMatch)) {
				$sInferredCategory = self::normalizeCategory($aMatch[1]);
				continue;
			}
			$sBullet = \preg_replace('/^(?:[-*•]|\d+[.)])\s+/', '', $sLine) ?? $sLine;
			if (\strlen($sBullet) < 4) {
				continue;
			}

			if (\preg_match('/^(?:action(?:\s+item)?|task|todo|next\s+step)\s*[:\-]\s*(.+)$/i', $sBullet, $aMatch)
				|| \preg_match('/^(?:review|send|reply|approve|complete|update|schedule|pay|submit|confirm|check|prepare)\b/i', $sBullet)
			) {
				$sTask = isset($aMatch[1]) ? \trim($aMatch[1]) : $sBullet;
				$sDue = null;
				if (\preg_match('/\b(\d{4}-\d{2}-\d{2})\b/', $sTask, $aDateMatch)) {
					$sDue = $aDateMatch[1];
				}
				if (\count($aActionItems) < 5) {
					$aActionItems[] = [
						'task' => $sTask,
						'assignee' => 'User',
						'due_date' => $sDue,
					];
				}
				continue;
			}

			if (\count($aTakeaways) < 6 && !\preg_match('/^[\{\}\[\]"]+$/', $sBullet) && !\str_starts_with($sBullet, '{"')) {
				$aTakeaways[] = $sBullet;
			}
		}

		if (empty($aTakeaways) && '' !== $sClean && !\str_starts_with($sClean, '{')) {
			$aSentences = \preg_split('/(?<=[.!?])\s+/', \preg_replace('/\s+/', ' ', $sClean) ?? $sClean) ?: [];
			foreach (\array_slice($aSentences, 0, 3) as $sSentence) {
				$sSentence = \trim($sSentence);
				if ('' !== $sSentence && \mb_strlen($sSentence, 'UTF-8') >= 12) {
					$aTakeaways[] = $sSentence;
				}
			}
		}

		// When provider returned empty/unusable output, extract concise fallback sentences from the email body
		if (empty($aTakeaways) && '' !== \trim((string) ($aEmailMeta['body'] ?? ''))) {
			$aBodyLines = \preg_split('/\r?\n/', (string) $aEmailMeta['body']) ?: [];
			$aProseLines = [];
			foreach ($aBodyLines as $sBLine) {
				$sBLine = \trim($sBLine);
				if ('' === $sBLine || \mb_strlen($sBLine, 'UTF-8') < 25 || \str_contains($sBLine, ' | ')) {
					continue;
				}
				if (\preg_match('/^\d+\.\s+[^\.\!\?]{3,60}$/', $sBLine)) {
					continue;
				}
				$aProseLines[] = $sBLine;
				if (\count($aProseLines) >= 12) {
					break;
				}
			}
			$sProse = \preg_replace('/\s+/', ' ', \implode(' ', $aProseLines)) ?? '';
			$aBodySentences = \preg_split('/(?<=[.!?])\s+/u', \trim($sProse)) ?: [];
			foreach ($aBodySentences as $sSentence) {
				$sSentence = \trim($sSentence);
				if (\mb_strlen($sSentence, 'UTF-8') >= 20) {
					$aTakeaways[] = \mb_strlen($sSentence, 'UTF-8') > 220
						? \mb_substr($sSentence, 0, 217, 'UTF-8') . '...'
						: $sSentence;
				}
				if (\count($aTakeaways) >= 3) {
					break;
				}
			}
		}

		if ('other' === $sInferredCategory) {
			$sCombined = \strtolower(($aEmailMeta['subject'] ?? '') . ' ' . ($aEmailMeta['body'] ?? '') . ' ' . $sClean);
			if (\preg_match('/\b(invoice|receipt|amount due|payment|billing)\b/', $sCombined)) {
				$sInferredCategory = 'invoice';
			} elseif (\preg_match('/\b(order|shipped|tracking|delivery|package)\b/', $sCombined)) {
				$sInferredCategory = 'order';
			} elseif (\preg_match('/\b(unsubscribe|discount|sale|offer|promo|% off)\b/', $sCombined)) {
				$sInferredCategory = 'promotion';
			} elseif (\preg_match('/\b(security|verification code|login|password)\b/', $sCombined)) {
				$sInferredCategory = 'security_alert';
			} elseif (\preg_match('/\b(meeting|project|q[1-4]|budget|deadline|review|team)\b/', $sCombined)) {
				$sInferredCategory = 'business_conversation';
			}
		}

		$aUrgency = self::computeHeuristicUrgency(
			(string) ($aEmailMeta['subject'] ?? ''),
			(string) ($aEmailMeta['body'] ?? $sClean),
			(int) ($aEmailMeta['priority'] ?? 3),
			$aActionItems
		);

		return [
			'category' => $sInferredCategory,
			'confidence_score' => $fConfidence,
			'key_takeaways' => $aTakeaways,
			'action_items' => $aActionItems,
			'urgency' => $aUrgency,
		];
	}

	private static function stripThinkTags(string $sText): string
	{
		$sStripped = \preg_replace('/<think>[\s\S]*?<\/think>/i', '', $sText) ?? $sText;
		$sStripped = \preg_replace('/<think>[\s\S]*$/i', '', $sStripped) ?? $sStripped;
		return \trim($sStripped);
	}

	private static function decodeJsonBlock(string $sRawText): mixed
	{
		$sTrimmed = self::stripThinkTags($sRawText);
		if ('' === $sTrimmed) {
			return null;
		}

		if (\preg_match('/```(?:json)?\s*([\s\S]*?)\s*```/i', $sTrimmed, $aMatch)) {
			$sTrimmed = \trim($aMatch[1]);
		}

		$mDecoded = \json_decode($sTrimmed, true);
		if (\JSON_ERROR_NONE === \json_last_error() && \is_array($mDecoded)) {
			return $mDecoded;
		}

		$iStart = \strpos($sTrimmed, '{');
		$iEnd = \strrpos($sTrimmed, '}');
		if (false !== $iStart && false !== $iEnd && $iEnd > $iStart) {
			$sSub = \substr($sTrimmed, $iStart, $iEnd - $iStart + 1);
			$mDecoded = \json_decode($sSub, true);
			if (\JSON_ERROR_NONE === \json_last_error() && \is_array($mDecoded)) {
				return $mDecoded;
			}
		}

		return null;
	}

	private static function normalizeCategory(string $sRaw): string
	{
		$sNorm = \strtolower(\preg_replace('/[\s\-]+/', '_', \trim($sRaw)) ?? '');
		if (\in_array($sNorm, self::ALLOWED_CATEGORIES, true)) {
			return $sNorm;
		}
		if (isset(self::CATEGORY_ALIASES[$sNorm])) {
			return self::CATEGORY_ALIASES[$sNorm];
		}
		return 'other';
	}

	private static function normalizeDueDate(string $sDate): ?string
	{
		$sTrimmed = \trim($sDate);
		if ('' === $sTrimmed || 'null' === \strtolower($sTrimmed) || 'none' === \strtolower($sTrimmed)) {
			return null;
		}
		if (\preg_match('/^\d{4}-\d{2}-\d{2}$/', $sTrimmed)) {
			return $sTrimmed;
		}
		$iTs = \strtotime($sTrimmed);
		return false !== $iTs ? \gmdate('Y-m-d', $iTs) : null;
	}

	private static function normalizeUrgency(mixed $mUrgency, array $aEmailMeta, array $aActionItems): array
	{
		$aHeuristic = self::computeHeuristicUrgency(
			(string) ($aEmailMeta['subject'] ?? ''),
			(string) ($aEmailMeta['body'] ?? ''),
			(int) ($aEmailMeta['priority'] ?? 3),
			$aActionItems
		);

		if (\is_array($mUrgency) && isset($mUrgency['score']) && \is_numeric($mUrgency['score'])) {
			$iScore = \max(0, \min(100, (int) $mUrgency['score']));
			$sLevel = isset($mUrgency['level']) && \in_array($mUrgency['level'], ['low', 'medium', 'high', 'critical'], true)
				? (string) $mUrgency['level']
				: self::scoreToLevel($iScore);
			$sReason = isset($mUrgency['reason']) && \is_string($mUrgency['reason']) && '' !== \trim($mUrgency['reason'])
				? \trim($mUrgency['reason'])
				: $aHeuristic['reason'];
			return [
				'score' => $iScore,
				'level' => $sLevel,
				'reason' => $sReason,
			];
		}

		return $aHeuristic;
	}

	private static function scoreToLevel(int $iScore): string
	{
		if ($iScore >= 85) {
			return 'critical';
		}
		if ($iScore >= 65) {
			return 'high';
		}
		if ($iScore >= 40) {
			return 'medium';
		}
		return 'low';
	}
}
