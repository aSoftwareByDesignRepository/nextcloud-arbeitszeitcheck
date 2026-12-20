<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Tests\Unit\Controller;

use OCA\ArbeitszeitCheck\Controller\WishController;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Momos 2026-12-17 finding 4: wish mutations must carry UserRateLimit —
 * the 25-wish cap bounds live rows, not create/delete churn (audit-log
 * write amplification). Mirrors RateLimitSurfaceContractTest's shape.
 */
class WishEndpointThrottleContractTest extends TestCase
{
	private function assertUserRateLimit(string $method, int $limit, int $period): void
	{
		$ref = new ReflectionMethod(WishController::class, $method);
		$attrs = $ref->getAttributes(UserRateLimit::class);
		$this->assertNotEmpty($attrs, "WishController::{$method} must have UserRateLimit");
		/** @var UserRateLimit $instance */
		$instance = $attrs[0]->newInstance();
		$this->assertSame($limit, $instance->getLimit(), "WishController::{$method} limit");
		$this->assertSame($period, $instance->getPeriod(), "WishController::{$method} period");
	}

	public function testStoreDeleteSubmitCarryUserRateLimit(): void
	{
		$this->assertUserRateLimit('store', 20, 60);
		$this->assertUserRateLimit('submit', 10, 60);
		$this->assertUserRateLimit('delete', 20, 60);
	}
}
