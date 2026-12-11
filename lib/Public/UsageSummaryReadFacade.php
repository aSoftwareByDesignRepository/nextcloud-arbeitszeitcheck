<?php

declare(strict_types=1);

namespace OCA\ArbeitszeitCheck\Public;

use OCA\ArbeitszeitCheck\Db\LicenseStateMapper;
use OCA\ArbeitszeitCheck\Db\MobileSeatMapper;
use OCA\ArbeitszeitCheck\Db\TimeEntryMapper;
use Psr\Log\LoggerInterface;

/**
 * SU-FM-06 — `check.usage` v1 pilot read facade.
 *
 * Counts-only usage signal for CustomerCheck's Money "Usage & expansion"
 * panel: distinct actors and entries in the last 30 days, plus licensed /
 * assigned mobile seats. No user ids, names or per-person rows ever leave
 * this app (NN-03); a `null` return means "cannot answer" (muted).
 *
 * Consumers probe `class_exists` + `FACADE_VERSION >= 1`, resolve via
 * `OCP\Server::get`, and must fail closed on absence. `$scopeRef` is the
 * app's own customer key — AZC is instance-wide, so it is accepted and
 * ignored (documented builder choice, same posture as the CUC probe).
 */
class UsageSummaryReadFacade
{
	public const FACADE_VERSION = 1;
	public const APP_ID = 'arbeitszeitcheck';

	public function __construct(
		private readonly TimeEntryMapper $timeEntries,
		private readonly LicenseStateMapper $licenseStates,
		private readonly MobileSeatMapper $mobileSeats,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @return array{appId:string,asOf:string,activeActors30d:int,entitiesCreated30d:int,seatsLicensed:?int,seatsAssigned:?int}|null
	 */
	public function summary(string $scopeRef, \DateTimeInterface $now): ?array
	{
		try {
			$since = \DateTimeImmutable::createFromInterface($now)->modify('-30 days');

			$state = $this->licenseStates->findCurrent();
			$licensed = $state !== null && (int)$state->getMobileSeats() > 0
				? (int)$state->getMobileSeats()
				: null;

			return [
				'appId' => self::APP_ID,
				'asOf' => $now->format(\DateTimeInterface::ATOM),
				'activeActors30d' => max(0, $this->timeEntries->countDistinctActorsStartedSince($since)),
				'entitiesCreated30d' => max(0, $this->timeEntries->countStartedSince($since)),
				'seatsLicensed' => $licensed,
				'seatsAssigned' => max(0, $this->mobileSeats->countSeats()),
			];
		} catch (\Throwable $e) {
			$this->logger->warning('check.usage: summary failed', ['exception' => $e]);
			return null;
		}
	}
}
