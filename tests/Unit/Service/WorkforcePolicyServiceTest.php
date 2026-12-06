<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Tests\Unit\Service;

use OCA\ArbeitszeitCheck\Constants;
use OCA\ArbeitszeitCheck\Db\AuditLogMapper;
use OCA\ArbeitszeitCheck\Exception\AdminUserProfileUpdateException;
use OCA\ArbeitszeitCheck\Service\TimeZoneService;
use OCA\ArbeitszeitCheck\Service\WorkforcePolicyService;
use OCA\ArbeitszeitCheck\Support\WorkforcePolicy;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

final class WorkforcePolicyServiceTest extends TestCase
{
	public function testSavePersistsValidatedPolicyAndIncrementsRevision(): void
	{
		[$service, $values] = $this->service();

		$result = $service->save([
			'pastCorrectionEnabled' => true,
			'employeeCorrectionRequestsEnabled' => true,
			'scopedManagerCorrectionApprovalEnabled' => true,
			'hourlyAbsenceTypes' => ['unpaid_leave', 'overtime_comp'],
			'yearEndManualEnabled' => true,
			'yearEndAnnualEnabled' => true,
			'yearEndResetPositive' => true,
			'yearEndWaiveNegative' => true,
			'yearEndTargetGroupIds' => ['admin'],
			'workforcePolicyRevision' => 0,
		], 'admin');

		self::assertSame(1, $result['revision']);
		self::assertSame('1', $values[Constants::CONFIG_WORKFORCE_POLICY_REVISION]);
		$stored = json_decode((string)$values[Constants::CONFIG_WORKFORCE_POLICY_JSON], true, 512, JSON_THROW_ON_ERROR);
		self::assertTrue($stored['pastCancellation']['enabled']);
		self::assertTrue($stored['pastCancellation']['employeeRequests']);
		self::assertSame(['unpaid_leave', 'overtime_comp'], $stored['hourlyAbsenceTypes']);
		self::assertTrue($stored['yearEnd']['manualEnabled']);
		self::assertSame(['admin'], $stored['yearEnd']['targetGroupIds']);
	}

	public function testSaveRejectsNonStrictBooleanWithoutPersistingPartialPolicy(): void
	{
		[$service, $values] = $this->service();

		try {
			$service->save([
				'pastCorrectionEnabled' => 'maybe',
				'workforcePolicyRevision' => 0,
			], 'admin');
			self::fail('A non-strict boolean was silently accepted.');
		} catch (AdminUserProfileUpdateException $e) {
			self::assertSame(422, $e->httpStatus);
			self::assertSame(WorkforcePolicyService::ERROR_POLICY_INVALID, $e->errorCode);
			self::assertArrayHasKey('pastCorrectionEnabled', $e->fieldErrors);
		}

		self::assertArrayNotHasKey(Constants::CONFIG_WORKFORCE_POLICY_JSON, $values->getArrayCopy());
		self::assertArrayNotHasKey(Constants::CONFIG_WORKFORCE_POLICY_REVISION, $values->getArrayCopy());
	}

	public function testValidateSaveNormalizesWithoutPersisting(): void
	{
		[$service, $values] = $this->service();

		$plan = $service->validateSave([
			'pastCorrectionEnabled' => true,
			'employeeCorrectionRequestsEnabled' => false,
			'scopedManagerCorrectionApprovalEnabled' => false,
			'hourlyAbsenceTypes' => ['unpaid_leave'],
			'workforcePolicyRevision' => 0,
		], 'admin');

		self::assertInstanceOf(WorkforcePolicy::class, $plan['next']);
		self::assertTrue($plan['next']->pastCorrectionEnabled);
		self::assertSame(['unpaid_leave'], $plan['next']->hourlyAbsenceTypes);
		self::assertArrayNotHasKey(Constants::CONFIG_WORKFORCE_POLICY_JSON, $values->getArrayCopy());
		self::assertArrayNotHasKey(Constants::CONFIG_WORKFORCE_POLICY_REVISION, $values->getArrayCopy());
	}

	public function testValidateSaveRejectsInvalidBeforeAnyPersistence(): void
	{
		[$service, $values] = $this->service();

		try {
			$service->validateSave([
				'pastCorrectionEnabled' => 'maybe',
				'workforcePolicyRevision' => 0,
			], 'admin');
			self::fail('A non-strict boolean was silently accepted.');
		} catch (AdminUserProfileUpdateException $e) {
			self::assertSame(422, $e->httpStatus);
			self::assertSame(WorkforcePolicyService::ERROR_POLICY_INVALID, $e->errorCode);
		}

		self::assertArrayNotHasKey(Constants::CONFIG_WORKFORCE_POLICY_JSON, $values->getArrayCopy());
		self::assertArrayNotHasKey(Constants::CONFIG_WORKFORCE_POLICY_REVISION, $values->getArrayCopy());
	}

	/** @return array{0: WorkforcePolicyService, 1: \ArrayObject<string,string>} */
	private function service(): array
	{
		$values = new \ArrayObject([]);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueString')->willReturnCallback(
			static fn (string $key, string $default = ''): string => $values[$key] ?? $default
		);
		$appConfig->method('setAppValueString')->willReturnCallback(
			static function (string $key, string $value) use ($values): bool {
				$values[$key] = $value;
				return true;
			}
		);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('groupExists')->willReturnCallback(static fn (string $gid): bool => $gid === 'admin');
		$audit = $this->createMock(AuditLogMapper::class);
		$config = $this->createMock(\OCP\IConfig::class);
		$config->method('getAppValue')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $key === Constants::CONFIG_APP_TIMEZONE ? 'Europe/Berlin' : $default
		);
		$tz = new TimeZoneService(
			$config,
			$this->createMock(\OCP\IDateTimeZone::class),
			$this->createMock(\OCP\IUserSession::class),
			new \Psr\Log\NullLogger(),
		);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $args = []) => empty($args) ? $text : vsprintf($text, $args));

		return [new WorkforcePolicyService($appConfig, $groups, $audit, $tz, $l10n), $values];
	}
}
