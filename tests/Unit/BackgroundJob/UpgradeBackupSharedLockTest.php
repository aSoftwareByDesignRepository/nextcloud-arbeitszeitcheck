<?php

declare(strict_types=1);

/**
 * Contract proof for the upgrade-backup coordination contract:
 * UpgradeBackupService::restore() holds LOCK_KEY exclusively — every
 * BackgroundJob that scans/writes app tables must take the SHARED lock,
 * skip on LockedException without doing work, and always release.
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Tests\Unit\BackgroundJob;

use OCA\ArbeitszeitCheck\BackgroundJob\AutoClockOutJob;
use OCA\ArbeitszeitCheck\BackgroundJob\BackfillAuditCaptureSourceJob;
use OCA\ArbeitszeitCheck\BackgroundJob\BreakReminderJob;
use OCA\ArbeitszeitCheck\BackgroundJob\ClockOutReminderJob;
use OCA\ArbeitszeitCheck\BackgroundJob\DailyComplianceCheckJob;
use OCA\ArbeitszeitCheck\BackgroundJob\KioskMaintenanceJob;
use OCA\ArbeitszeitCheck\BackgroundJob\LicenseMaintenanceJob;
use OCA\ArbeitszeitCheck\BackgroundJob\ManagerPendingApprovalDigestJob;
use OCA\ArbeitszeitCheck\BackgroundJob\MissingTimeEntryJob;
use OCA\ArbeitszeitCheck\BackgroundJob\MonthClosureAutoFinalizeJob;
use OCA\ArbeitszeitCheck\BackgroundJob\OvertimeTrafficLightJob;
use OCA\ArbeitszeitCheck\BackgroundJob\PaidBreakRecomputeJob;
use OCA\ArbeitszeitCheck\BackgroundJob\StampIdempotencyCleanupJob;
use OCA\ArbeitszeitCheck\BackgroundJob\TransferApplyJob;
use OCA\ArbeitszeitCheck\BackgroundJob\VacationRolloverJob;
use OCA\ArbeitszeitCheck\BackgroundJob\WorkLogPullJob;
use OCA\ArbeitszeitCheck\BackgroundJob\YearEndAnnualJob;
use OCA\ArbeitszeitCheck\Db\KioskStampIdempotencyMapper;
use OCA\ArbeitszeitCheck\Db\MobileStampIdempotencyMapper;
use OCA\ArbeitszeitCheck\Service\MonthClosureService;
use OCA\ArbeitszeitCheck\Service\UpgradeBackupService;
use OCA\ArbeitszeitCheck\Service\OutboundMailRateLimitService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class UpgradeBackupSharedLockTest extends TestCase
{
	/** Every app BackgroundJob — the whole family is wired into the contract. */
	private const JOB_CLASSES = [
		AutoClockOutJob::class,
		BackfillAuditCaptureSourceJob::class,
		BreakReminderJob::class,
		ClockOutReminderJob::class,
		DailyComplianceCheckJob::class,
		KioskMaintenanceJob::class,
		LicenseMaintenanceJob::class,
		ManagerPendingApprovalDigestJob::class,
		MissingTimeEntryJob::class,
		MonthClosureAutoFinalizeJob::class,
		OvertimeTrafficLightJob::class,
		PaidBreakRecomputeJob::class,
		StampIdempotencyCleanupJob::class,
		TransferApplyJob::class,
		VacationRolloverJob::class,
		WorkLogPullJob::class,
		YearEndAnnualJob::class,
	];

	/**
	 * Static contract: every job class (a) declares an ILockingProvider
	 * constructor dependency and (b) its source acquires the shared lock on
	 * UpgradeBackupService::LOCK_KEY and releases it in a finally.
	 */
	public function testEveryJobIsWiredIntoSharedLockContract(): void
	{
		foreach (self::JOB_CLASSES as $class) {
			$ref = new \ReflectionClass($class);
			$ctor = $ref->getConstructor();
			$this->assertNotNull($ctor, $class);
			$hasLockDep = false;
			foreach ($ctor->getParameters() as $p) {
				$t = $p->getType();
				if ($t instanceof \ReflectionNamedType && $t->getName() === ILockingProvider::class) {
					$hasLockDep = true;
				}
			}
			$this->assertTrue($hasLockDep, "$class constructor lacks an ILockingProvider dependency");

			$file = $ref->getFileName();
			$this->assertNotFalse($file, $class);
			$src = (string)file_get_contents($file);
			$this->assertStringContainsString('UpgradeBackupService::LOCK_KEY', $src, $class);
			$this->assertStringContainsString('ILockingProvider::LOCK_SHARED', $src, $class);
			$this->assertStringContainsString('releaseLock(UpgradeBackupService::LOCK_KEY', $src, $class);
			$this->assertStringContainsString('} finally {', $src, $class);
			$this->assertImportedAppClassesResolve($src, $class);
		}
		// Sanity: the contract really does cover the whole BackgroundJob dir —
		// no silently missed class when a fifteenth job lands.
		$dir = dirname((string)(new \ReflectionClass(self::JOB_CLASSES[0]))->getFileName());
		$onDisk = [];
		foreach (glob($dir . '/*Job.php') ?: [] as $f) {
			$onDisk[] = 'OCA\\ArbeitszeitCheck\\BackgroundJob\\' . basename($f, '.php');
		}
		sort($onDisk);
		$declared = self::JOB_CLASSES;
		sort($declared);
		$this->assertSame($onDisk, $declared, 'JOB_CLASSES must enumerate every *Job.php in lib/BackgroundJob');
	}

	/**
	 * FM-02 (2026-12-09): reminder/missing-entry hour gates must read the
	 * APP timezone via TimeZoneService — never the server wall clock.
	 * Pins zero `date('G'|'H'|'g'|'h')` calls anywhere in lib/ (NN-03)
	 * and the TimeZoneService constructor dependency on the three gated
	 * jobs (DI resolves them from info.xml, so a missing dep is a boot
	 * failure, not a silent skip).
	 */
	public function testReminderJobsGateOnAppTimezoneNotServerClock(): void
	{
		$appRoot = dirname(__DIR__, 3);
		$libDir = $appRoot . '/lib';
		$this->assertDirectoryExists($libDir);
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($libDir, \FilesystemIterator::SKIP_DOTS)
		);
		$hits = [];
		foreach ($iterator as $file) {
			if (!$file->isFile() || substr($file->getFilename(), -4) !== '.php') {
				continue;
			}
			$src = (string)file_get_contents($file->getPathname());
			if (preg_match("/\\bdate\\(\\s*['\"][GHgh]['\"]\\s*\\)/", $src) === 1) {
				$hits[] = str_replace($libDir . '/', 'lib/', $file->getPathname());
			}
		}
		$this->assertSame([], $hits, 'Server wall-clock hour gates in lib/: ' . implode(', ', $hits));

		foreach ([ClockOutReminderJob::class, BreakReminderJob::class, MissingTimeEntryJob::class] as $class) {
			$ref = new \ReflectionClass($class);
			$ctor = $ref->getConstructor();
			$this->assertNotNull($ctor, $class);
			$deps = [];
			foreach ($ctor->getParameters() as $i => $p) {
				$t = $p->getType();
				if ($t instanceof \ReflectionNamedType) {
					$deps[$t->getName()] = $i;
				}
			}
			$this->assertArrayHasKey(
				\OCA\ArbeitszeitCheck\Service\TimeZoneService::class,
				$deps,
				$class . ' must take a TimeZoneService for its hour gate'
			);
			$src = (string)file_get_contents((string)$ref->getFileName());
			// App-TZ hour gate: either nowInStorage()->format('G') directly, or
			// a storage-timezone DateTime formatted with 'G' (MissingTimeEntryJob
			// shape since e1cbd542). Both read the app TZ, never the server clock
			// (the date('G') scan above covers the server-clock side).
			$this->assertStringContainsString("format('G')", $src, $class . ' must format an hour gate');
			$this->assertMatchesRegularExpression(
				"/nowInStorage\\(\\)|storageTimeZone\\(\\)/",
				$src,
				$class . ' must derive its hour gate from the app storage timezone'
			);
		}

		// BreakReminderJob: the TimeZoneService param sits BEFORE the
		// nullable trailing BreakPolicyResolver so autowiring keeps the
		// optional resolver last (spec FM-02).
		$breakDeps = [];
		foreach ((new \ReflectionClass(BreakReminderJob::class))->getConstructor()->getParameters() as $i => $p) {
			$t = $p->getType();
			if ($t instanceof \ReflectionNamedType) {
				$breakDeps[$t->getName()] = $i;
			}
		}
		$this->assertLessThan(
			$breakDeps[\OCA\ArbeitszeitCheck\Support\BreakPolicyResolver::class] ?? PHP_INT_MAX,
			$breakDeps[\OCA\ArbeitszeitCheck\Service\TimeZoneService::class],
			'BreakReminderJob TimeZoneService must precede the nullable BreakPolicyResolver'
		);
	}

	private function assertImportedAppClassesResolve(string $src, string $jobClass): void
	{
		preg_match_all(
			'/^use\\s+(OCA\\\\ArbeitszeitCheck\\\\[A-Za-z0-9_\\\\]+)(?:\\s+as\\s+[A-Za-z0-9_]+)?;/m',
			$src,
			$matches,
		);
		foreach (array_unique($matches[1]) as $fqcn) {
			$this->assertTrue(
				class_exists($fqcn) || interface_exists($fqcn) || trait_exists($fqcn) || enum_exists($fqcn),
				$jobClass . ' imports missing app symbol ' . $fqcn,
			);
		}
	}

	private function invokeRun(object $job, $argument = null): void
	{
		$m = new \ReflectionMethod($job, 'run');
		$m->invoke($job, $argument);
	}

	private function lockedProvider(): ILockingProvider
	{
		$locking = $this->createMock(ILockingProvider::class);
		$locking->method('acquireLock')
			->with(UpgradeBackupService::LOCK_KEY, ILockingProvider::LOCK_SHARED)
			->willThrowException(new LockedException('restore in progress'));
		return $locking;
	}

	public function testLockedOutJobSkipsWithoutTouchingAppTables(): void
	{
		$mobile = $this->createMock(MobileStampIdempotencyMapper::class);
		$mobile->expects($this->never())->method('deleteOlderThan');
		$kiosk = $this->createMock(KioskStampIdempotencyMapper::class);
		$kiosk->expects($this->never())->method('deleteOlderThan');

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with($this->stringContains('skipping'), $this->arrayHasKey('app'));

		$time = $this->createMock(ITimeFactory::class);
		// Time must never be consulted — the skip happens before any work.
		$time->expects($this->never())->method('getTime');

		$job = new StampIdempotencyCleanupJob(
			$time,
			$mobile,
			$kiosk,
			$logger,
			$this->lockedProvider(),
			$this->createMock(OutboundMailRateLimitService::class),
		);
		$this->invokeRun($job);
	}

	public function testLockedOutQueuedJobDefersWithoutDoingWork(): void
	{
		// PaidBreakRecomputeJob is a QueuedJob — a skip would lose the queued
		// work (the oc_jobs row is already gone) and the enqueue marker would
		// swallow a fresh enqueue, so the job re-queues itself instead.
		$jobList = $this->createMock(\OCP\BackgroundJob\IJobList::class);
		$argument = [PaidBreakRecomputeJob::ARG_USER_ID => 'u1'];
		$jobList->expects($this->once())->method('add')
			->with(PaidBreakRecomputeJob::class, $argument);

		$timeEntries = $this->createMock(\OCA\ArbeitszeitCheck\Db\TimeEntryMapper::class);
		$timeEntries->expects($this->never())->method('findChunkByUserAfterId');
		$tracking = $this->createMock(\OCA\ArbeitszeitCheck\Service\TimeTrackingService::class);
		$tracking->expects($this->never())->method('recomputePaidBreaksForUserSpan');
		$audit = $this->createMock(\OCA\ArbeitszeitCheck\Db\AuditLogMapper::class);
		$audit->expects($this->never())->method('logAction');

		$job = new PaidBreakRecomputeJob(
			$this->createMock(ITimeFactory::class),
			$timeEntries,
			$this->createMock(\OCA\ArbeitszeitCheck\Db\UserWorkingTimeModelMapper::class),
			$tracking,
			$audit,
			$jobList,
			$this->createMock(LoggerInterface::class),
			$this->lockedProvider(),
		);
		$this->invokeRun($job, $argument);
	}

	public function testSharedLockIsReleasedWhenWorkThrows(): void
	{
		// acquire+release must bracket the work even when it blows up —
		// a leaked shared lock would starve the exclusive restore.
		$locking = $this->createMock(ILockingProvider::class);
		$locking->expects($this->once())->method('acquireLock')
			->with(UpgradeBackupService::LOCK_KEY, ILockingProvider::LOCK_SHARED, $this->isType('string'));
		$locking->expects($this->once())->method('releaseLock')
			->with(UpgradeBackupService::LOCK_KEY, ILockingProvider::LOCK_SHARED);

		$service = $this->createMock(MonthClosureService::class);
		$service->method('runAutomaticFinalizeForAllUsers')
			->willThrowException(new \RuntimeException('db gone'));

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')
			->with($this->stringContains('Month closure auto-finalize job failed'));

		$job = new MonthClosureAutoFinalizeJob(
			$this->createMock(ITimeFactory::class),
			$service,
			$logger,
			$locking,
		);
		$this->invokeRun($job);
	}

	public function testHappyPathAcquiresAndReleasesSharedLock(): void
	{
		$locking = $this->createMock(ILockingProvider::class);
		$locking->expects($this->once())->method('acquireLock')
			->with(UpgradeBackupService::LOCK_KEY, ILockingProvider::LOCK_SHARED, $this->isType('string'));
		$locking->expects($this->once())->method('releaseLock')
			->with(UpgradeBackupService::LOCK_KEY, ILockingProvider::LOCK_SHARED);

		$service = $this->createMock(MonthClosureService::class);
		$service->method('runAutomaticFinalizeForAllUsers')
			->willReturn(['finalized' => 0, 'pending_correction' => 0, 'errors' => 0]);

		$job = new MonthClosureAutoFinalizeJob(
			$this->createMock(ITimeFactory::class),
			$service,
			$this->createMock(LoggerInterface::class),
			$locking,
		);
		$this->invokeRun($job);
	}
}
