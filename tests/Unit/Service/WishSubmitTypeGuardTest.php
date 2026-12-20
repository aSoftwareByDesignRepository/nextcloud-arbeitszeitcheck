<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Tests\Unit\Service;

use OCA\ArbeitszeitCheck\Constants;
use OCA\ArbeitszeitCheck\Db\Absence;
use OCA\ArbeitszeitCheck\Db\AbsenceMapper;
use OCA\ArbeitszeitCheck\Exception\BusinessRuleException;
use OCA\ArbeitszeitCheck\Service\AbsenceService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IConfig;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * Momos 2026-12-17 finding 3: submitWish must refuse a `planned` row that
 * is not a vacation wish — conversion validates under vacation rules, so
 * a foreign-typed row would ship a request that never passed its own
 * create validation.
 */
class WishSubmitTypeGuardTest extends TestCase
{
	private AbsenceMapper $absenceMapper;
	private AbsenceService $service;

	protected function setUp(): void
	{
		parent::setUp();
		$this->absenceMapper = $this->createMock(AbsenceMapper::class);
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(
			static fn (string $app, string $key, string $default): string =>
				$key === Constants::CONFIG_PLANNED_ABSENCES_ENABLED ? '1' : $default
		);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);

		$ref = new \ReflectionClass(AbsenceService::class);
		$this->service = $ref->newInstanceWithoutConstructor();
		foreach ([
			'absenceMapper' => $this->absenceMapper,
			'config' => $config,
			'l10n' => $l10n,
		] as $prop => $val) {
			$p = $ref->getProperty($prop);
			$p->setAccessible(true);
			$p->setValue($this->service, $val);
		}
	}

	private function wishRow(string $type): Absence
	{
		$wish = new Absence();
		$wish->setId(7);
		$wish->setUserId('alice');
		$wish->setType($type);
		$wish->setStatus(Absence::STATUS_PLANNED);
		$wish->setStartDate(new \DateTime('+10 days'));
		$wish->setEndDate(new \DateTime('+14 days'));
		$wish->setCreatedAt(new \DateTime('-1 day'));
		$wish->setUpdatedAt(new \DateTime('-1 hour'));
		return $wish;
	}

	public function testNonVacationPlannedRowCannotSubmit(): void
	{
		$this->absenceMapper->method('find')->with(7)->willReturn(
			$this->wishRow(Absence::TYPE_SICK_LEAVE)
		);
		$this->expectException(DoesNotExistException::class);
		$this->service->submitWish(7, ['expectedUpdatedAt' => 'x'], 'alice');
	}

	public function testVacationWishPassesTypeGuardToCasCheck(): void
	{
		$this->absenceMapper->method('find')->with(7)->willReturn(
			$this->wishRow(Absence::TYPE_VACATION)
		);
		// Missing CAS token → 'conflict', NOT DoesNotExistException — proves
		// the row cleared the type guard and reached the real CAS check.
		try {
			$this->service->submitWish(7, [], 'alice');
			$this->fail('expected BusinessRuleException conflict');
		} catch (BusinessRuleException $e) {
			$this->assertSame('conflict', $e->getReasonCode());
		}
	}
}
