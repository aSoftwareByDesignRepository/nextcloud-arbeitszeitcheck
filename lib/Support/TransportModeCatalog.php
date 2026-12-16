<?php

declare(strict_types=1);

/**
 * Shared transport-mode catalog (absence-planning pack FM-01).
 *
 * Single server-authoritative enumeration of transport modes with localized
 * labels, consumed by business-trip segments AND absence-request
 * supplements. Previously the list lived only on
 * {@see \OCA\ArbeitszeitCheck\Db\BusinessTripSegment::MODES}; the segment
 * constant now delegates here so adding a code (e.g. `company_car`, the
 * Halberstadt "Dienstwagen" ask) lands everywhere at once.
 *
 * `company_car` semantics: "a company vehicle is used" — deliberately
 * neutral on who drives; distinct from `car_driver` (own car) and
 * `car_passenger`.
 *
 * Unknown codes are never rendered raw to users: {@see label()} falls back
 * to the `other` label and logs `unknown_transport_mode` so legacy rows
 * degrade safely instead of leaking an enum oracle.
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Support;

use OCP\IL10N;

final class TransportModeCatalog
{
	public const CAR_DRIVER = 'car_driver';
	public const CAR_PASSENGER = 'car_passenger';
	public const TRAIN = 'train';
	public const PLANE = 'plane';
	public const PUBLIC_TRANSPORT = 'public_transport';
	public const BICYCLE = 'bicycle';
	public const WALKING = 'walking';
	public const OTHER = 'other';
	public const COMPANY_CAR = 'company_car';

	/**
	 * Canonical enumeration order — the previous 8
	 * BusinessTripSegment::MODES values plus `company_car` appended
	 * (additive only; existing option order untouched).
	 *
	 * @var list<string>
	 */
	public const CODES = [
		self::CAR_DRIVER,
		self::CAR_PASSENGER,
		self::TRAIN,
		self::PLANE,
		self::PUBLIC_TRANSPORT,
		self::BICYCLE,
		self::WALKING,
		self::OTHER,
		self::COMPANY_CAR,
	];

	/**
	 * @return list<string>
	 */
	public static function codes(): array
	{
		return self::CODES;
	}

	public static function isValid(string $code): bool
	{
		return in_array($code, self::CODES, true);
	}

	/**
	 * Localized display label for a transport-mode code. Unknown codes
	 * (legacy rows, future clients) return the `other` label — the raw
	 * code is never exposed (NN-10: no enum oracle, no ugly rendering).
	 */
	public static function label(IL10N $l, string $code): string
	{
		return match ($code) {
			self::CAR_DRIVER => $l->t('Car (driver)'),
			self::CAR_PASSENGER => $l->t('Car (passenger)'),
			self::TRAIN => $l->t('Train'),
			self::PLANE => $l->t('Plane'),
			self::PUBLIC_TRANSPORT => $l->t('Public transport'),
			self::BICYCLE => $l->t('Bicycle'),
			self::WALKING => $l->t('Walking'),
			self::OTHER => $l->t('Other'),
			self::COMPANY_CAR => $l->t('Company car'),
			default => self::unknownLabel($l, $code),
		};
	}

	private static function unknownLabel(IL10N $l, string $code): string
	{
		\OCP\Log\logger('arbeitszeitcheck')->warning('unknown_transport_mode', [
			'app' => 'arbeitszeitcheck',
			'event' => 'unknown_transport_mode',
			'codeHash' => substr(hash('sha256', $code), 0, 12),
		]);
		return $l->t('Other');
	}
}
