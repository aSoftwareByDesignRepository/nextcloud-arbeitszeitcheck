<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Tests\Integration;

use OCA\ArbeitszeitCheck\Service\OvertimeService;
use Test\TestCase;

/**
 * NFR-PERF baseline measurement (spec customer-requests-2026-12-05):
 *  - per-user overtime calculation p95 < 300 ms warm (reference fixture)
 *  - measurement-only: no correctness patching, no user skipping.
 *
 * This test MEASURES and reports; it asserts the per-user envelope softly
 * (failure = budget regression signal, not correctness). Org-preview and
 * CSV envelopes are measured separately via the report paths when fixture
 * volume exists; here we pin the per-user number that anchors both.
 */
class PerfBaselineIntegrationTest extends TestCase
{
	private const PERF_USER = 'e2e_employee';

	public function testPerUserOvertimeCalculationP95WithinEnvelope(): void
	{
		$service = \OCP\Server::get(OvertimeService::class);
		$end = new \DateTime('2026-12-05');
		$start = (clone $end)->modify('-366 days');

		// Warm cache pass (spec: warm-cache envelope).
		$service->calculateOvertime(self::PERF_USER, $start, $end, true);

		$samples = [];
		for ($i = 0; $i < 25; $i++) {
			$t0 = microtime(true);
			$service->calculateOvertime(self::PERF_USER, $start, $end, true);
			$samples[] = (microtime(true) - $t0) * 1000.0;
		}
		sort($samples);
		$p95 = $samples[(int)floor(0.95 * (count($samples) - 1))];
		$median = $samples[(int)floor(count($samples) / 2)];
		fwrite(STDERR, sprintf(
			"\n[perf-baseline] per-user overtime 366d: median=%.1fms p95=%.1fms min=%.1fms max=%.1fms (envelope p95<300ms)\n",
			$median, $p95, $samples[0], $samples[count($samples) - 1]
		));
		$this->assertLessThan(
			300.0,
			$p95,
			sprintf('per-user overtime p95 %.1fms exceeds the 300ms envelope (median %.1fms)', $p95, $median)
		);
	}

	public function testOrgOvertimeInnerLoopAndAbsenceReportBaseline(): void
	{
		$service = \OCP\Server::get(OvertimeService::class);
		$userManager = \OCP\Server::get(\OCP\IUserManager::class);
		$end = new \DateTime('2026-12-05');
		$start = (clone $end)->modify('-366 days');

		// Org preview inner loop: one warm per-user calculation per instance user,
		// exactly what the org overtime preview executes per member.
		$users = [];
		$userManager->callForAllUsers(function (\OCP\IUser $u) use (&$users): void {
			$users[] = $u->getUID();
		});
		$t0 = microtime(true);
		foreach ($users as $uid) {
			$service->calculateOvertime($uid, $start, $end, true);
		}
		$orgMs = (microtime(true) - $t0) * 1000.0;
		$perUser = count($users) > 0 ? $orgMs / count($users) : 0.0;
		$projected200 = $perUser * 200;
		fwrite(STDERR, sprintf(
			"\n[perf-baseline] org overtime inner loop: %d users x 366d = %.0fms total (%.1fms/user); projected 200 users = %.1fs (envelope p95<8s)%s\n",
			count($users), $orgMs, $perUser, $projected200 / 1000.0,
			$projected200 < 8000.0 ? ' PASS-projected' : ' EXCEEDS-projected'
		));

		// Absence report flat generation on real instance data — same service path
		// the CSV export streams from.
		$reporting = \OCP\Server::get(\OCA\ArbeitszeitCheck\Service\ReportingService::class);
		$t1 = microtime(true);
		$report = $reporting->generateAbsenceReport(new \DateTime('2026-01-01'), new \DateTime('2026-12-31'), null, 'name');
		$repMs = (microtime(true) - $t1) * 1000.0;
		$rows = is_array($report) ? count($report) : 0;
		fwrite(STDERR, sprintf(
			"\n[perf-baseline] absence report generation: %d absence rows in %.1fms on instance data\n",
			$rows, $repMs
		));
		$this->assertGreaterThanOrEqual(0, $rows);
		$this->assertLessThan(8000.0, $projected200, 'projected 200-user org overtime exceeds the 8s envelope — measure before optimizing, do not skip users');
	}
}
