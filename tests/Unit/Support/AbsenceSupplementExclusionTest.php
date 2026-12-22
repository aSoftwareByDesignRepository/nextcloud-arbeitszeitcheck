<?php

declare(strict_types=1);

/**
 * Slice A supplement exclusion pin (absence-planning-pack FM-03 AC-5 / NN-03).
 *
 * Supplement values are approval context, never accounting data: no export,
 * feed, mail or notification surface may serialize transport_mode or the
 * estimated cost. This is the static half of the export-diff contract — the
 * golden export test would only catch a leak that a fixture happens to carry,
 * while this pin fails the moment any of these consumers learns the field.
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Tests\Unit\Support;

use OCA\ArbeitszeitCheck\Db\Absence;
use PHPUnit\Framework\TestCase;

class AbsenceSupplementExclusionTest extends TestCase
{
	private function appFile(string $rel): string
	{
		$src = file_get_contents(dirname(__DIR__, 3) . '/' . $rel);
		$this->assertNotFalse($src, "cannot read $rel");
		return $src;
	}

	/**
	 * Every outbound surface that must stay supplement-free. Export = CSV,
	 * DATEV and calculation proof; feed/mail = iCal + notification mails;
	 * notifications = in-app bells.
	 */
	public function testNoOutboundSurfaceReadsSupplementFields(): void
	{
		$needles = ['transportMode', 'transport_mode', 'estimatedCost', 'estimated_cost'];
		$surfaces = [
			'lib/Controller/ExportController.php',
			'lib/Service/DatevExportService.php',
			'lib/Service/OutlookIcalSubscriptionFeedService.php',
			'lib/Service/AbsenceIcalMailService.php',
			'lib/Service/CalculationProofExportService.php',
			'lib/Service/AbsenceNotificationMailService.php',
			'lib/Service/NotificationService.php',
		];
		foreach ($surfaces as $file) {
			$src = $this->appFile($file);
			foreach ($needles as $needle) {
				$this->assertStringNotContainsString(
					$needle,
					$src,
					"$file must never read/write supplement field '$needle' (NN-03: display-only, owner/manager surfaces)"
				);
			}
		}
	}

	/**
	 * Positive control: the fields DO exist on the owner/manager summary, so
	 * the pin above cannot pass vacuously by the fields having been renamed.
	 */
	public function testOwnerManagerSummaryCarriesSupplements(): void
	{
		$src = $this->appFile('lib/Db/Absence.php');
		foreach (['transportMode', 'transportModeLabel', 'estimatedCostAmount', 'estimatedCostCurrency'] as $needle) {
			$this->assertStringContainsString($needle, $src, "Absence::getSummary must expose $needle");
		}
	}

	/**
	 * Peer payload is a separate whitelist (never derived from getSummary) —
	 * pin that the peer row builder does not mention the fields.
	 */
	public function testPeerPayloadBuilderStaysSupplementFree(): void
	{
		$src = $this->appFile('lib/Service/TeamPlanningService.php');
		$peerStart = strpos($src, 'private function peerRow');
		$this->assertNotFalse($peerStart);
		$peerEnd = strpos($src, 'public function query', $peerStart);
		$this->assertNotFalse($peerEnd);
		$peerRow = substr($src, $peerStart, $peerEnd - $peerStart);
		foreach (['transport', 'estimatedCost', 'cost'] as $needle) {
			$this->assertStringNotContainsString($needle, $peerRow);
		}
	}
}
