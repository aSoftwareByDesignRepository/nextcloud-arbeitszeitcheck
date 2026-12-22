<?php

declare(strict_types=1);

/**
 * FM-04 health-masking parity: the iCal team feed and the team-planning peer
 * payload must share ONE masking rule (AbsencePrivacyLabel), never two copies.
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Tests\Unit\Support;

use OCA\ArbeitszeitCheck\Db\Absence;
use OCA\ArbeitszeitCheck\Support\AbsencePrivacyLabel;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

class AbsencePrivacyLabelTest extends TestCase
{
	private function l10n(): IL10N
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);
		return $l10n;
	}

	private function absence(string $type): Absence
	{
		$a = new Absence();
		$a->setType($type);
		return $a;
	}

	public function testHealthTypesAreMaskedToGenericAbsence(): void
	{
		foreach ([Absence::TYPE_SICK_LEAVE, Absence::TYPE_CHILD_SICK] as $type) {
			$this->assertSame('Absence', AbsencePrivacyLabel::label($this->l10n(), $this->absence($type)));
		}
	}

	public function testNonHealthTypesStayTyped(): void
	{
		$this->assertSame('Vacation', AbsencePrivacyLabel::label($this->l10n(), $this->absence(Absence::TYPE_VACATION)));
	}

	/**
	 * Both shared surfaces consume the one component. A second local masking
	 * branch in either file fails this pin (the spec's parity contract).
	 */
	public function testBothConsumersUseTheSharedRule(): void
	{
		foreach ([
			'lib/Service/OutlookIcalSubscriptionFeedService.php',
			'lib/Service/TeamPlanningService.php',
		] as $file) {
			$src = file_get_contents(dirname(__DIR__, 3) . '/' . $file);
			$this->assertNotFalse($src);
			$this->assertStringContainsString('AbsencePrivacyLabel::label', $src, "$file must use the shared masking rule");
		}
	}
}
