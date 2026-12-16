<?php

declare(strict_types=1);

/**
 * FM-01 contract: shared transport-mode catalog + company_car additive
 * extension; BusinessTripSegment::MODES stays a working delegating alias.
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Tests\Unit\Support;

use OCA\ArbeitszeitCheck\Db\BusinessTripSegment;
use OCA\ArbeitszeitCheck\Support\TransportModeCatalog;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

class TransportModeCatalogTest extends TestCase
{
	private function l10n(): IL10N
	{
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn ($text) => $text);
		return $l;
	}

	public function testCodesContainPreviousEightPlusCompanyCar(): void
	{
		$codes = TransportModeCatalog::codes();
		foreach (['car_driver', 'car_passenger', 'train', 'plane', 'public_transport', 'bicycle', 'walking', 'other'] as $legacy) {
			$this->assertContains($legacy, $codes);
		}
		$this->assertContains('company_car', $codes);
		$this->assertSame(9, count($codes));
		$this->assertSame(count($codes), count(array_unique($codes)));
		// company_car appended last — existing option order untouched.
		$this->assertSame('company_car', end($codes));
	}

	public function testIsValid(): void
	{
		$this->assertTrue(TransportModeCatalog::isValid('company_car'));
		$this->assertTrue(TransportModeCatalog::isValid('car_driver'));
		$this->assertFalse(TransportModeCatalog::isValid('companyCar'));
		$this->assertFalse(TransportModeCatalog::isValid('dienstwagen'));
		$this->assertFalse(TransportModeCatalog::isValid(''));
		$this->assertFalse(TransportModeCatalog::isValid("car_driver\0junk"));
	}

	public function testSegmentModesDelegatesToCatalog(): void
	{
		// AC-3: the old public constant must return the previous 8 + company_car.
		$this->assertSame(TransportModeCatalog::CODES, BusinessTripSegment::MODES);
		$this->assertContains(BusinessTripSegment::MODE_COMPANY_CAR, BusinessTripSegment::MODES);
		$this->assertSame('company_car', BusinessTripSegment::MODE_COMPANY_CAR);
	}

	public function testLabelRendersLocalizedStrings(): void
	{
		$l = $this->l10n();
		$this->assertSame('Company car', TransportModeCatalog::label($l, 'company_car'));
		$this->assertSame('Car (driver)', TransportModeCatalog::label($l, 'car_driver'));
		$this->assertSame('Other', TransportModeCatalog::label($l, 'other'));
	}

	public function testUnknownCodeFallsBackToOtherLabelNeverRawCode(): void
	{
		$l = $this->l10n();
		// AC-2 / NN-10: an unknown stored code must render the `other` label,
		// never the raw code (enum oracle + UX).
		$this->assertSame('Other', TransportModeCatalog::label($l, 'totally_unknown_mode'));
		$this->assertSame('Other', TransportModeCatalog::label($l, '<script>alert(1)</script>'));
	}
}
