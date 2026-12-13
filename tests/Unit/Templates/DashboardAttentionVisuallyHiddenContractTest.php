<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Tests\Unit\Templates;

use PHPUnit\Framework\TestCase;

class DashboardAttentionVisuallyHiddenContractTest extends TestCase
{
	public function testDashboardPrefixedVisuallyHiddenUsesGlobalUtilityRule(): void
	{
		$root = dirname(__DIR__, 3);
		$template = (string)file_get_contents($root . '/templates/dashboard.php');
		$css = (string)file_get_contents($root . '/css/app.css');

		$this->assertStringContainsString('id="azc-attention-status" class="azc-visually-hidden"', $template);
		$this->assertStringContainsString('class="azc-attention__kind azc-visually-hidden"', $template);

		$selectorPattern = '/(?:^|\n)\.visually-hidden\s*,\s*\n?\.azc-visually-hidden\s*\{|(?:^|\n)\.azc-visually-hidden\s*,\s*\n?\.visually-hidden\s*\{/';
		$this->assertMatchesRegularExpression($selectorPattern, $css);

		$at = strpos($css, '.azc-visually-hidden');
		$this->assertNotFalse($at);
		$end = strpos($css, '}', $at);
		$this->assertNotFalse($end);
		$rule = substr($css, $at, $end - $at);

		$dashboardCss = (string)file_get_contents($root . '/css/dashboard.css');
		$this->assertMatchesRegularExpression(
			'/#app-content-wrapper\s+\.azc-attention__list\s*\{[^}]*list-style-type:\s*none;/s',
			$dashboardCss,
			'attention list must beat the app typographic ul disc cascade with an ID-scoped rule',
		);
		$this->assertMatchesRegularExpression(
			'/\.azc-attention__item\s*\{[^}]*list-style:\s*none;/s',
			$dashboardCss,
			'attention list items must suppress their own marker cascade, not rely on ul inheritance',
		);

		foreach ([
			'position: absolute !important;',
			'width: 1px !important;',
			'height: 1px !important;',
			'margin: -1px !important;',
			'padding: 0 !important;',
			'border: 0 !important;',
			'overflow: hidden !important;',
			'clip-path: inset(50%) !important;',
			'white-space: nowrap !important;',
		] as $declaration) {
			$this->assertStringContainsString($declaration, $rule);
		}
	}

	public function testAttentionTeacherUsesTheSharedDismissibleCalloutRecipe(): void
	{
		$root = dirname(__DIR__, 3);
		$template = (string)file_get_contents($root . '/templates/dashboard.php');

		$this->assertMatchesRegularExpression(
			'/<div class="azc-callout azc-callout--neutral azc-hint__body" id="attention-teacher" role="note" aria-labelledby="attention-teacher-title"/',
			$template,
			'attention teacher must use the shared neutral callout shell with an accessible title relationship',
		);
		$this->assertMatchesRegularExpression(
			'/<div class="azc-hint__header">[\s\S]*?azc-hint__title[\s\S]*?data-hint-dismiss="attention-teacher"[\s\S]*?<\/div>\s*<p class="azc-callout__text">/',
			$template,
			'dismiss control must stay aligned in the callout header before the body copy',
		);
		$this->assertStringContainsString('<?php p($l->t(\'How it works\')); ?>', $template);
	}
}
