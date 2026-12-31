<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Service;

use OCP\IConfig;

final class InstanceBrandService
{
	public const FALLBACK_NAME = 'Nextcloud';

	public function __construct(
		private readonly IConfig $config,
	) {
	}

	public function name(): string
	{
		$name = trim((string)$this->config->getAppValue('theming', 'name', self::FALLBACK_NAME));
		return $name !== '' ? $name : self::FALLBACK_NAME;
	}
}
