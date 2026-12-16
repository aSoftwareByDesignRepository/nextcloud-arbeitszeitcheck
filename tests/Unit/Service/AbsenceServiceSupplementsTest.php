<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Tests\Unit\Service;

use OCA\ArbeitszeitCheck\Constants;
use OCA\ArbeitszeitCheck\Db\Absence;
use OCA\ArbeitszeitCheck\Exception\BusinessRuleException;
use OCA\ArbeitszeitCheck\Service\AbsenceService;
use OCP\IConfig;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * Slice A supplements (absence-planning-pack FM-03): the private
 * applyRequestSupplements() gate is exercised directly — flag-off drops
 * silently, flag-on validates strictly, currency is always server-derived.
 */
class AbsenceServiceSupplementsTest extends TestCase
{
	private IConfig $config;
	private AbsenceService $service;
	private \ReflectionMethod $method;

	protected function setUp(): void
	{
		parent::setUp();
		$this->config = $this->createMock(IConfig::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);

		$ref = new \ReflectionClass(AbsenceService::class);
		$this->service = $ref->newInstanceWithoutConstructor();
		foreach (['config' => $this->config, 'l10n' => $l10n] as $prop => $val) {
			$p = $ref->getProperty($prop);
			$p->setAccessible(true);
			$p->setValue($this->service, $val);
		}
		$this->method = $ref->getMethod('applyRequestSupplements');
		$this->method->setAccessible(true);
	}

	private function withMap(string $mapJson, string $currency = 'EUR'): void
	{
		$this->config->method('getAppValue')->willReturnCallback(
			static function (string $app, string $key, string $default) use ($mapJson, $currency): string {
				return match ($key) {
					Constants::CONFIG_ABSENCE_REQUEST_SUPPLEMENTS_V1 => $mapJson,
					Constants::CONFIG_ABSENCE_REQUEST_COST_CURRENCY => $currency,
					default => $default,
				};
			}
		);
	}

	private function apply(Absence $absence, array $data): void
	{
		$this->method->invoke($this->service, $absence, $data);
	}

	private function vacationAbsence(): Absence
	{
		$a = new Absence();
		$a->setType(Absence::TYPE_VACATION);
		return $a;
	}

	public function testFlagOffDropsSupplementsSilently(): void
	{
		$this->withMap('{}');
		$a = $this->vacationAbsence();
		$this->apply($a, ['transport_mode' => 'company_car', 'estimated_cost' => '12,50']);
		self::assertNull($a->getTransportMode());
		self::assertNull($a->getEstimatedCostAmount());
		self::assertNull($a->getEstimatedCostCurrency());
	}

	public function testFlagOnTransportSetsKnownMode(): void
	{
		$this->withMap('{"vacation":{"transport":true}}');
		$a = $this->vacationAbsence();
		$this->apply($a, ['transport_mode' => 'company_car']);
		self::assertSame('company_car', $a->getTransportMode());
	}

	public function testFlagOnTransportRejectsUnknownMode(): void
	{
		$this->withMap('{"vacation":{"transport":true}}');
		$this->expectException(BusinessRuleException::class);
		$this->expectExceptionMessage('Unknown mode of transport.');
		$this->apply($this->vacationAbsence(), ['transport_mode' => 'teleporter']);
	}

	public function testFlagOnCostParsesAmountAndStampsServerCurrency(): void
	{
		$this->withMap('{"vacation":{"estimated_cost":true}}', 'CHF');
		$a = $this->vacationAbsence();
		$this->apply($a, ['estimated_cost' => '123,45']);
		self::assertSame(123.45, $a->getEstimatedCostAmount());
		self::assertSame('CHF', $a->getEstimatedCostCurrency());
	}

	public function testClientSuppliedCurrencyIsIgnored(): void
	{
		$this->withMap('{"vacation":{"estimated_cost":true}}', 'EUR');
		$a = $this->vacationAbsence();
		$this->apply($a, ['estimated_cost' => '10', 'estimated_cost_currency' => 'USD']);
		self::assertSame('EUR', $a->getEstimatedCostCurrency());
	}

	public function testFlagOnCostRejectsMalformedAmount(): void
	{
		$this->withMap('{"vacation":{"estimated_cost":true}}');
		$this->expectException(BusinessRuleException::class);
		$this->apply($this->vacationAbsence(), ['estimated_cost' => 'abc']);
	}

	public function testTypeNotFlaggedStillDrops(): void
	{
		// Map flags sick only; vacation submission must not land.
		$this->withMap('{"sick":{"transport":true,"estimated_cost":true}}');
		$a = $this->vacationAbsence();
		$this->apply($a, ['transport_mode' => 'company_car', 'estimated_cost' => '5']);
		self::assertNull($a->getTransportMode());
		self::assertNull($a->getEstimatedCostAmount());
	}
}
