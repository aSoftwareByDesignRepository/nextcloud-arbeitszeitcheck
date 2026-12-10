<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Tests\Unit\Templates;

use PHPUnit\Framework\TestCase;

/**
 * Warning attention counts use the semantic warning tint/ink pair. The pale
 * `--color-warning` surface token is not a solid fill and must not return.
 */
class DashboardAttentionWarningContractTest extends TestCase
{
	public function testWarningAttentionCountUsesWarningTintAndInk(): void
	{
		$css = (string)file_get_contents(dirname(__DIR__, 3) . '/css/dashboard.css');
		$needle = '.azc-attention__item--warn .azc-attention__count {';
		$at = strpos($css, $needle);
		$this->assertNotFalse($at);
		$rule = substr($css, $at, (int)strpos($css, '}', $at) - $at);

		$this->assertStringContainsString('background: var(--azc-tint-warning);', $rule);
		$this->assertStringContainsString('color: var(--color-warning-text, var(--color-main-text));', $rule);
		$this->assertStringNotContainsString('background: var(--color-warning);', $rule);
	}
}
