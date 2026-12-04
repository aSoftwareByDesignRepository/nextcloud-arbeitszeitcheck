<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Tests\Unit\Controller;

use OCA\ArbeitszeitCheck\Controller\ManagerController;
use PHPUnit\Framework\TestCase;

final class ManagerCsvRecordSeparatorTest extends TestCase
{
	public function testDisplayNameCarriageReturnIsQuotedOrNeutralized(): void
	{
		$controller = (new \ReflectionClass(ManagerController::class))->newInstanceWithoutConstructor();
		$method = new \ReflectionMethod(ManagerController::class, 'csvEscape');
		$method->setAccessible(true);

		$carriageReturn = $method->invoke($controller, "Alice\rforged-row");
		$lineFeed = $method->invoke($controller, "Alice\nforged-row");

		self::assertSame("\"Alice\rforged-row\"", $carriageReturn);
		self::assertSame("\"Alice\nforged-row\"", $lineFeed);
	}
}
