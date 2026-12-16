<?php

declare(strict_types=1);

/**
 * FM-02/FM-03 contract: supplement policy parsing (fail-closed), cost
 * grammar, currency validation, and normalizeForSave semantics
 * (unknown_absence_type atomic reject; inactive custom rows preserved).
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Tests\Unit\Support;

use OCA\ArbeitszeitCheck\Constants;
use OCA\ArbeitszeitCheck\Support\AbsenceSupplementPolicy;
use OCP\AppFramework\Services\IAppConfig;
use PHPUnit\Framework\TestCase;

class AbsenceSupplementPolicyTest extends TestCase
{
	private function configWith(string $supplements = '{}', string $currency = 'EUR'): IAppConfig
	{
		$config = $this->createMock(IAppConfig::class);
		$config->method('getAppValueString')->willReturnCallback(
			static function (string $key, string $default = '') use ($supplements, $currency): string {
				if ($key === Constants::CONFIG_ABSENCE_REQUEST_SUPPLEMENTS_V1) {
					return $supplements;
				}
				if ($key === Constants::CONFIG_ABSENCE_REQUEST_COST_CURRENCY) {
					return $currency;
				}
				return $default;
			}
		);
		return $config;
	}

	public function testMalformedJsonFailsClosedToEmptyPolicy(): void
	{
		foreach (['not-json', '{broken', 'null', '"x"', '[]'] as $bad) {
			$this->assertSame([], AbsenceSupplementPolicy::map($this->configWith($bad)), $bad);
		}
	}

	public function testMapNormalizesFlags(): void
	{
		$map = AbsenceSupplementPolicy::map($this->configWith(
			'{"business_trip":{"transport":true,"estimated_cost":false}}'
		));
		$this->assertTrue($map['business_trip']['transport']);
		$this->assertFalse($map['business_trip']['estimated_cost']);
	}

	public function testWantsRespectsPerFieldFlags(): void
	{
		$config = $this->configWith('{"vacation":{"transport":false,"estimated_cost":true}}');
		$this->assertFalse(AbsenceSupplementPolicy::wants($config, 'vacation', 'transport'));
		$this->assertTrue(AbsenceSupplementPolicy::wants($config, 'vacation', 'estimated_cost'));
		$this->assertFalse(AbsenceSupplementPolicy::wants($config, 'sick_leave', 'transport'));
	}

	public function testCostCurrencyValidation(): void
	{
		$this->assertSame('CHF', AbsenceSupplementPolicy::costCurrency($this->configWith('{}', 'chf')));
		$this->assertSame('EUR', AbsenceSupplementPolicy::costCurrency($this->configWith('{}', 'EURO'))); // 4 letters → default
		$this->assertSame('EUR', AbsenceSupplementPolicy::costCurrency($this->configWith('{}', 'e1r')));
		$this->assertTrue(AbsenceSupplementPolicy::isValidCurrency('JPY'));
		$this->assertFalse(AbsenceSupplementPolicy::isValidCurrency('eur2'));
	}

	public function testParseCostGrammarAndRange(): void
	{
		$this->assertSame(1234.56, AbsenceSupplementPolicy::parseCost('1234.56'));
		$this->assertSame(1234.56, AbsenceSupplementPolicy::parseCost('1234,56')); // comma ok
		$this->assertSame(9999999.99, AbsenceSupplementPolicy::parseCost('9999999.99'));
		$this->assertSame(0.0, AbsenceSupplementPolicy::parseCost('0'));
		$this->assertNull(AbsenceSupplementPolicy::parseCost(''));
		$this->assertNull(AbsenceSupplementPolicy::parseCost('   '));
		foreach (['10000000', '9999999.999', '1e5', 'NaN', '-1', 'abc', '1.2.3', '12345678'] as $bad) {
			try {
				AbsenceSupplementPolicy::parseCost($bad);
				$this->fail("expected reject: $bad");
			} catch (\InvalidArgumentException $e) {
				$this->assertSame('invalid_estimated_cost', $e->getMessage());
			}
		}
	}

	public function testNormalizeForSaveRejectsUnknownType(): void
	{
		try {
			AbsenceSupplementPolicy::normalizeForSave(['definitely_not_a_type' => ['transport' => true]], []);
			$this->fail('expected unknown_absence_type');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('unknown_absence_type', $e->getMessage());
		}
	}

	public function testNormalizeForSaveSparseAndPreservesStoredRows(): void
	{
		$stored = ['sick_leave' => ['transport' => true, 'estimated_cost' => false]];
		$json = AbsenceSupplementPolicy::normalizeForSave(
			['business_trip' => ['transport' => true, 'estimated_cost' => true]],
			$stored
		);
		$out = json_decode($json, true);
		$this->assertSame(['transport' => true, 'estimated_cost' => true], $out['business_trip']);
		// stored row for a type absent from input survives (deactivated customs
		// keep config — re-activating restores it)
		$this->assertSame(['transport' => true, 'estimated_cost' => false], $out['sick_leave']);
		// sparse: types with all flags off are not stored
		$this->assertArrayNotHasKey('vacation', $out);
	}

	public function testNormalizeForSaveClearsFlags(): void
	{
		$json = AbsenceSupplementPolicy::normalizeForSave(
			['vacation' => ['transport' => false, 'estimated_cost' => false]],
			['vacation' => ['transport' => true, 'estimated_cost' => true]]
		);
		$this->assertSame('{}', $json);
	}
}
