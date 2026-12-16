<?php

declare(strict_types=1);

/**
 * Slice A — request supplement policy (absence-planning-pack FM-02/FM-03).
 *
 * Reads/writes the org config `absence_request_supplements_v1`
 * ({"<typeCode>":{"transport":bool,"estimated_cost":bool}}) and the cost
 * currency `absence_request_cost_currency`.
 *
 * Fail-closed everywhere: malformed JSON → empty policy (feature off);
 * unknown type codes are rejected on WRITE (400 unknown_absence_type) and
 * ignored on READ — the stored row for a deactivated custom type survives
 * (re-activating restores it) but is never rendered or applied.
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Support;

use OCA\ArbeitszeitCheck\Constants;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IConfig;

final class AbsenceSupplementPolicy
{
	public const FIELD_TRANSPORT = 'transport';
	public const FIELD_ESTIMATED_COST = 'estimated_cost';
	public const FIELDS = [self::FIELD_TRANSPORT, self::FIELD_ESTIMATED_COST];

	/** Bounded admin-UI catalog; any ^[A-Z]{3}$ code remains valid (free code). */
	public const CURRENCIES = ['EUR', 'CHF', 'PLN', 'GBP', 'USD', 'SEK', 'DKK', 'NOK', 'CZK', 'HUF'];
	public const DEFAULT_CURRENCY = 'EUR';
	public const CURRENCY_PATTERN = '/^[A-Z]{3}$/';

	/** Cost grammar: 0..9999999.99, '.' or ',' decimal separator, ≤2 decimals. */
	public const COST_PATTERN = '/^\d{1,7}([.,]\d{1,2})?$/';
	public const COST_MAX = 9999999.99;

	private function __construct()
	{
	}

	/**
	 * Effective stored map, normalized to {type: {transport:bool, estimated_cost:bool}}.
	 * Malformed/absent config → [] (feature off). Unknown types are kept in the
	 * returned raw map for write-merge purposes — callers should consult
	 * {@see wants()} per active type rather than iterate blindly.
	 *
	 * @return array<string, array{transport: bool, estimated_cost: bool}>
	 */
	public static function map($source): array
	{
		$raw = self::read($source, Constants::CONFIG_ABSENCE_REQUEST_SUPPLEMENTS_V1, '{}');
		$decoded = json_decode($raw, true);
		if (!is_array($decoded)) {
			return [];
		}
		$out = [];
		foreach ($decoded as $type => $flags) {
			if (!is_string($type) || $type === '' || !is_array($flags)) {
				continue;
			}
			$out[$type] = [
				self::FIELD_TRANSPORT => $flags[self::FIELD_TRANSPORT] === true || $flags[self::FIELD_TRANSPORT] === 1,
				self::FIELD_ESTIMATED_COST => $flags[self::FIELD_ESTIMATED_COST] === true || $flags[self::FIELD_ESTIMATED_COST] === 1,
			];
		}
		return $out;
	}

	/** Does this absence type ask for the given supplement field? */
	public static function wants($source, string $type, string $field): bool
	{
		$row = self::map($source)[$type] ?? null;
		return $row !== null && ($row[$field] ?? false) === true;
	}

	/** Org currency for new cost rows; invalid stored values fall back to EUR. */
	public static function costCurrency($source): string
	{
		$code = strtoupper(trim(self::read($source, Constants::CONFIG_ABSENCE_REQUEST_COST_CURRENCY, self::DEFAULT_CURRENCY)));
		return preg_match(self::CURRENCY_PATTERN, $code) === 1 ? $code : self::DEFAULT_CURRENCY;
	}

	/**
	 * Normalize a config source into a raw stored string — accepts either
	 * config API (IAppConfig service in controllers, OCP\IConfig in
	 * services) or a raw stored value directly.
	 */
	private static function read($source, string $key, string $default): string
	{
		if (is_string($source)) {
			return $source;
		}
		if ($source instanceof IAppConfig) {
			return $source->getAppValueString($key, $default);
		}
		if ($source instanceof IConfig) {
			return $source->getAppValue('arbeitszeitcheck', $key, $default);
		}
		return $default;
	}

	public static function isValidCurrency(string $code): bool
	{
		return preg_match(self::CURRENCY_PATTERN, $code) === 1;
	}

	/**
	 * Parse a client-supplied cost string. Returns the normalized float, or
	 * null when the input is empty (field not submitted). Throws on malformed.
	 *
	 * @throws \InvalidArgumentException
	 */
	public static function parseCost(mixed $raw): ?float
	{
		if ($raw === null || is_array($raw)) {
			throw new \InvalidArgumentException('invalid_estimated_cost');
		}
		$s = trim((string)$raw);
		if ($s === '') {
			return null;
		}
		if (preg_match(self::COST_PATTERN, $s) !== 1) {
			throw new \InvalidArgumentException('invalid_estimated_cost');
		}
		$v = (float)str_replace(',', '.', $s);
		if ($v < 0 || $v > self::COST_MAX) {
			throw new \InvalidArgumentException('invalid_estimated_cost');
		}
		return $v;
	}

	/**
	 * Validate submitted supplement matrix keys + normalize to the canonical
	 * sparse JSON for storage.
	 *
	 * - Any submitted key not known to AbsenceTypeCatalog (built-ins + ALL
	 *   custom rows incl. inactive) → throws with 'unknown_absence_type'
	 *   (caller maps it to 400, atomically rejecting the whole save).
	 * - Rows for types absent from $input keep their stored flags via
	 *   AbsenceTypeCatalog::normalizeEventMatrix — a deactivated custom type
	 *   (not rendered in the matrix) must not lose its config on save.
	 * - Output is sparse: only rows with ≥1 flag on are stored.
	 *
	 * @param array<string, mixed> $input
	 * @param array<string, mixed> $stored current stored map
	 * @return string canonical JSON for appConfig
	 * @throws \InvalidArgumentException message = reason code
	 */
	public static function normalizeForSave(array $input, array $stored): string
	{
		foreach (array_keys($input) as $type) {
			if (!is_string($type) || !AbsenceTypeCatalog::isValid($type)) {
				throw new \InvalidArgumentException('unknown_absence_type');
			}
		}
		$matrix = AbsenceTypeCatalog::normalizeEventMatrix($input, self::FIELDS, $stored);
		$sparse = [];
		foreach ($matrix as $type => $flags) {
			$flags = [
				self::FIELD_TRANSPORT => ($flags[self::FIELD_TRANSPORT] ?? false) === true,
				self::FIELD_ESTIMATED_COST => ($flags[self::FIELD_ESTIMATED_COST] ?? false) === true,
			];
			if ($flags[self::FIELD_TRANSPORT] || $flags[self::FIELD_ESTIMATED_COST]) {
				$sparse[$type] = $flags;
			}
		}
		return $sparse === [] ? '{}' : (json_encode($sparse, JSON_UNESCAPED_SLASHES) ?: '{}');
	}

	/**
	 * Matrix rows for the admin UI: one row per ACTIVE type, built-ins first
	 * (catalog order), then active customs, with effective stored flags.
	 *
	 * @param IAppConfig|IConfig|string $source
	 * @param \OCP\IL10N $l
	 * @return list<array{code: string, label: string, transport: bool, estimated_cost: bool}>
	 */
	public static function adminRows($source, \OCP\IL10N $l): array
	{
		$map = self::map($source);
		$labels = AbsenceTypeCatalog::creatableLabels($l);
		$builtinOrder = AbsenceTypeCatalog::ORDER;
		$activeCustoms = AbsenceTypeCatalog::activeCustomTypeCodes();

		$rows = [];
		foreach (array_merge($builtinOrder, $activeCustoms) as $code) {
			if (!isset($labels[$code])) {
				continue;
			}
			$row = $map[$code] ?? null;
			$rows[] = [
				'code' => $code,
				'label' => $labels[$code],
				'transport' => $row[self::FIELD_TRANSPORT] ?? false,
				'estimated_cost' => $row[self::FIELD_ESTIMATED_COST] ?? false,
			];
		}
		return $rows;
	}
}
