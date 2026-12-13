<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Tests\Unit\Templates;

use PHPUnit\Framework\TestCase;

class TimeEntriesEmptyWrapContractTest extends TestCase
{
	public function testGenericTableEmptyCellsRestoreWrapping(): void
	{
		$root = dirname(__DIR__, 3);
		$template = (string)file_get_contents($root . '/templates/time-entries.php');
		$css = (string)file_get_contents($root . '/css/common/page-patterns.css');

		$this->assertStringContainsString('class="azc-table-empty"', $template);
		$this->assertMatchesRegularExpression(
			'/\.table\s+td\.azc-table-empty[^{}]*\{[^}]*white-space:\s*normal;/s',
			$css,
			'generic .table empty cells must override the core nowrap cascade',
		);
		$this->assertMatchesRegularExpression(
			'/\.table\s+td\.azc-table-empty[^{}]*\{[^}]*overflow-wrap:\s*break-word;/s',
			$css,
			'empty-state copy must be allowed to break instead of crossing the cell edge',
		);
	}
}
