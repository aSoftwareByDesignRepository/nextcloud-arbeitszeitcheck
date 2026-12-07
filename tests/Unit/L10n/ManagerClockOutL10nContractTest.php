<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Tests\Unit\L10n;

use PHPUnit\Framework\TestCase;

/**
 * Manager clock-out copy is consumed through window.ArbeitszeitCheck.l10n
 * keyed entries, not directly through OC.L10N. A cataloged msgid therefore
 * still renders as English fallback when templates/common/manager-correction-l10n.php
 * forgets to export the key. Keep the JS key inventory, the server-exported
 * bundle, and every shipped catalog in lockstep.
 */
class ManagerClockOutL10nContractTest extends TestCase
{
	private const JS_SOURCE = 'js/manager-time-entries.js';
	private const L10N_TEMPLATE = 'templates/common/manager-correction-l10n.php';

	/** Legitimate invariant loanwords may equal the English msgid in some locales. */
	private const IDENTITY_TRANSLATION_ALLOWLIST = [
		'Status' => true,
	];

	/** @return array<string, string> key => English fallback msgid */
	private static function consumedClockOutPairs(): array
	{
		$source = (string)file_get_contents(self::appRoot() . '/' . self::JS_SOURCE);
		preg_match_all(
			'/\bt\(\s*[\'"](clockOut[A-Za-z0-9_]*)[\'"]\s*,\s*[\'"]((?:\\\\.|[^\'"\\\\])*)[\'"]/s',
			$source,
			$matches,
			PREG_SET_ORDER
		);
		$pairs = [];
		foreach ($matches as $match) {
			$key = $match[1];
			$msgid = stripcslashes($match[2]);
			if (isset($pairs[$key]) && $pairs[$key] !== $msgid) {
				self::fail("Inconsistent fallback msgids for {$key}");
			}
			$pairs[$key] = $msgid;
		}
		ksort($pairs, SORT_STRING);
		return $pairs;
	}

	/** @return array<string, string> exported key => server-side msgid */
	private static function exportedClockOutPairs(): array
	{
		$template = (string)file_get_contents(self::appRoot() . '/' . self::L10N_TEMPLATE);
		preg_match_all(
			'/[\'"](clockOut[A-Za-z0-9_]*)[\'"]\s*=>\s*\$l->t\(\s*[\'"]((?:\\\\.|[^\'"\\\\])*)[\'"]\s*\)/s',
			$template,
			$matches,
			PREG_SET_ORDER
		);
		$pairs = [];
		foreach ($matches as $match) {
			$pairs[$match[1]] = stripcslashes($match[2]);
		}
		ksort($pairs, SORT_STRING);
		return $pairs;
	}

	private static function appRoot(): string
	{
		return dirname(__DIR__, 3);
	}

	/** @return list<string> */
	private static function locales(): array
	{
		$locales = [];
		foreach (glob(self::appRoot() . '/l10n/*.json') ?: [] as $file) {
			$locales[] = basename($file, '.json');
		}
		sort($locales);
		return $locales;
	}

	/** @return array<string, mixed> */
	private static function translations(string $locale): array
	{
		$data = json_decode((string)file_get_contents(self::appRoot() . '/l10n/' . $locale . '.json'), true);
		return $data['translations'] ?? [];
	}

	public function testJsClockOutKeyInventoryIsComplete(): void
	{
		$pairs = self::consumedClockOutPairs();
		foreach ([
			'clockOutSuggestedEnd',
			'clockOutNoSuggestedEnd',
			'clockOutPreviewWaiting',
			'clockOutPreviewInvalid',
			'clockOutCrossesMidnight',
			'clockOutPreviewTitle',
			'clockOutPreviewDuration',
			'clockOutPreviewChecking',
			'clockOutPreviewServerOk',
			'clockOutPreviewRequired',
			'clockOutMissingVersion',
		] as $requiredKey) {
			$this->assertArrayHasKey($requiredKey, $pairs, "JS regression inventory lost {$requiredKey}");
		}
		$this->assertGreaterThanOrEqual(23, count($pairs), 'clockOut key extraction must not silently collapse');
	}

	public function testServerBundleExportsExactlyTheConsumedClockOutKeys(): void
	{
		$consumed = self::consumedClockOutPairs();
		$exported = self::exportedClockOutPairs();
		$this->assertSame(
			array_keys($consumed),
			array_keys($exported),
			"manager-correction-l10n.php keyed export drifted from manager-time-entries.js consumption\nMissing export: " . implode(', ', array_diff(array_keys($consumed), array_keys($exported))) . "\nUnexpected export: " . implode(', ', array_diff(array_keys($exported), array_keys($consumed)))
		);
		foreach ($consumed as $key => $msgid) {
			$this->assertSame($msgid, $exported[$key] ?? null, "{$key} must export its exact JS fallback msgid through server-side translation");
		}
	}

	public function testEveryLocaleCatalogTranslatesTheClockOutMsgidsInJsonAndJs(): void
	{
		$missingJson = $identityJson = $missingJs = [];
		foreach (self::consumedClockOutPairs() as $key => $msgid) {
			foreach (self::locales() as $locale) {
				$translations = self::translations($locale);
				if (!isset($translations[$msgid]) || $translations[$msgid] === '') {
					$missingJson[] = "{$locale}:{$key}";
				} elseif (
					$locale !== 'en'
					&& $translations[$msgid] === $msgid
					&& !isset(self::IDENTITY_TRANSLATION_ALLOWLIST[$msgid])
				) {
					$identityJson[] = "{$locale}:{$key}";
				}
				$js = (string)file_get_contents(self::appRoot() . '/l10n/' . $locale . '.js');
				if (!str_contains($js, json_encode($msgid, JSON_UNESCAPED_UNICODE))) {
					$missingJs[] = "{$locale}:{$key}";
				}
			}
		}
		$this->assertSame([], $missingJson, 'Missing clock-out msgids in .json: ' . implode(' | ', $missingJson));
		$this->assertSame([], $identityJson, 'English fallback clock-out msgids outside en: ' . implode(' | ', $identityJson));
		$this->assertSame([], $missingJs, 'Missing clock-out msgids in .js mirrors: ' . implode(' | ', $missingJs));
	}

	public function testChineseClockOutCopyNeverUsesCourseSenseForWorkSessions(): void
	{
		$forbiddenCourseTerms = [
			'zh_CN' => '课程',
			'zh_TW' => '課程',
		];
		$canonicalSessionTerms = [
			'zh_CN' => '工作时段',
			'zh_TW' => '工作階段',
		];
		$sessionBoundaryMsgid = 'The end must be after the start of the session.';

		foreach ($forbiddenCourseTerms as $locale => $courseTerm) {
			$translations = self::translations($locale);
			$violations = [];
			foreach (self::consumedClockOutPairs() as $key => $msgid) {
				$raw = $translations[$msgid] ?? '';
				foreach (is_array($raw) ? $raw : [$raw] as $value) {
					if (is_string($value) && str_contains($value, $courseTerm)) {
						$violations[] = "{$key}:{$msgid}";
					}
				}
			}
			$this->assertSame([], $violations, "{$locale} clock-out copy must not render work sessions as course/class nouns: " . implode(' | ', $violations));

			$this->assertArrayHasKey($sessionBoundaryMsgid, $translations, "{$locale} lost the session-boundary clock-out msgid");
			$this->assertStringContainsString(
				$canonicalSessionTerms[$locale],
				(string)$translations[$sessionBoundaryMsgid],
				"{$locale} session-boundary copy must use the catalog canonical work-session term"
			);
		}
	}
}
