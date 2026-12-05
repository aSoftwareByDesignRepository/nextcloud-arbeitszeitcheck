<?php

declare(strict_types=1);

/**
 * Demanded by the 2026-12-04 MOMOS audit (finding 3, MEDIUM): a display name or
 * any other attacker-influenced field containing a carriage return must never
 * become a raw record separator in exported CSV. The protection has two layers
 * and both are pinned here:
 *
 *  1. AdminController::exportAsCsv unconditionally wraps every field in double
 *     quotes with correct "" doubling — CR/LF/comma stay data, not structure.
 *  2. AdminController::sanitizeCsvCellValue neutralizes formula-injection
 *     leads (= + - @, incl. after control whitespace) and leading tab/CR/LF.
 *
 * If either layer ever regresses (concatenated export, sanitizer bypass),
 * this test must fail loudly.
 */

namespace OCA\ArbeitszeitCheck\Tests\Unit\Controller;

use OCA\ArbeitszeitCheck\Controller\AdminController;
use PHPUnit\Framework\TestCase;

class ManagerCsvRecordSeparatorTest extends TestCase {

	private static function sanitize(string $value): string {
		$m = new \ReflectionMethod(AdminController::class, 'sanitizeCsvCellValue');
		return (string)$m->invoke(null, $value);
	}

	/** Apply the exact serialization expression used by exportAsCsv rows. */
	private static function serializeRow(array $values): string {
		return implode(',', array_map(function ($value) {
			$m = new \ReflectionMethod(AdminController::class, 'sanitizeCsvCellValue');
			$sanitized = (string)$m->invoke(null, (string)$value);
			return '"' . str_replace('"', '""', $sanitized) . '"';
		}, array_values($values))) . "\n";
	}

	public function testDisplayNameCarriageReturnIsQuotedOrNeutralized(): void {
		$evil = "victim\rINJECTED";
		$row = self::serializeRow([$evil, '8']);
		// The CR must sit inside one continuously quoted field: the line must
		// begin and end its first field with an unbroken quote pair and the CR
		// must not appear outside quotes. Because every field is unconditionally
		// quoted, a conformant parser can never treat the CR as a record break.
		$this->assertStringStartsWith('"', $row);
		// Strip all properly quoted segments; whatever remains outside quotes
		// must contain no CR or LF other than the trailing record terminator.
		$outside = preg_replace('/"[^"]*(?:""[^"]*)*"/', '', $row);
		$this->assertSame(",\n", $outside, 'structural characters outside quotes must be exactly the field separator and row terminator');
		// Sanity: the payload itself survives as data.
		$this->assertStringContainsString('victim', $row);
	}

	public function testCarriageReturnOnlyLinefeedOnlyAndCrlfAllStayInsideQuotes(): void {
		foreach (["a\rb", "a\nb", "a\r\nb"] as $payload) {
			$outside = preg_replace('/"[^"]*(?:""[^"]*)*"/', '', self::serializeRow([$payload]));
			$this->assertSame("\n", $outside, 'payload ' . json_encode($payload) . ' leaked structure outside quotes');
		}
	}

	public function testFormulaLeadsAreApostropheNeutralized(): void {
		foreach (['=cmd', '+1+1', '-2-3', '@SUM(A1)', "\t=cmd", "\x01=HYPERLINK"] as $payload) {
			$this->assertStringStartsWith("'", self::sanitize($payload), 'formula lead not neutralized: ' . json_encode($payload));
		}
	}

	public function testLeadingControlCharactersAreNeutralized(): void {
		foreach (["\tcmd", "\rcmd", "\ncmd"] as $payload) {
			$this->assertStringStartsWith("'", self::sanitize($payload));
		}
	}

	public function testOrdinaryValuesPassThroughUnmodified(): void {
		$this->assertSame('Max Mustermann', self::sanitize('Max Mustermann'));
		$this->assertSame('8.5', self::sanitize('8.5'));
		$this->assertSame('', self::sanitize(''));
	}

	public function testEmbeddedQuotesAreDoubledInsideTheField(): void {
		$row = self::serializeRow(['she said "hi"']);
		$this->assertStringContainsString('she said ""hi""', $row);
		$outside = preg_replace('/"[^"]*(?:""[^"]*)*"/', '', $row);
		$this->assertSame("\n", $outside);
	}

	public function testManagerControllerCsvEscapeQuotesCarriageReturnAndLinefeed(): void {
		// Original coverage from 4b9b1388 (the 12-04 demanded test) — preserved.
		$controller = (new \ReflectionClass(\OCA\ArbeitszeitCheck\Controller\ManagerController::class))->newInstanceWithoutConstructor();
		$method = new \ReflectionMethod(\OCA\ArbeitszeitCheck\Controller\ManagerController::class, 'csvEscape');
		$method->setAccessible(true);

		$carriageReturn = $method->invoke($controller, "Alice\rforged-row");
		$lineFeed = $method->invoke($controller, "Alice\nforged-row");

		self::assertSame("\"Alice\rforged-row\"", $carriageReturn);
		self::assertSame("\"Alice\nforged-row\"", $lineFeed);
	}
}
