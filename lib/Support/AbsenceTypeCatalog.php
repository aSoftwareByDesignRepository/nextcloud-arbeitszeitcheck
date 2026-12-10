<?php

declare(strict_types=1);

/**
 * Single source of truth for absence types.
 *
 * The type set used to be duplicated across ~15 lists/maps (validation, labels,
 * mail/iCal/PDF builders, admin settings, statistics). Every consumer must read
 * the enumeration and the per-type metadata from here so adding a type can no
 * longer silently miss a call site.
 *
 * Two kinds of types compose here:
 *
 * - **Built-ins** ({@see self::ORDER}): code-level semantics (crediting, guards,
 *   stats grouping) and labels translated through the static l10n catalogs.
 * - **Custom types** (`custom_*` rows in `at_custom_absence`): administrator-
 *   defined "weitere betriebliche Fehlzeiten". Labels come from the DB row
 *   (base `label` + optional per-locale `label_i18n` map); semantics are
 *   data-driven (`soll_credit`, `max_days`). Inactive rows stay in `all()`/
 *   `labels()` so historical absences keep a resolvable label, but are
 *   excluded from `creatable*()` so no new request can use them.
 *
 * The custom-type lookup is lazily loaded and request-cached via
 * {@see Server::get()} (same pattern as `AbsenceService`). Any failure —
 * pre-migration installs, CLI repair contexts, unit tests without a DB —
 * degrades to built-ins only. Admin write paths must call
 * {@see resetCustomTypeCache()} after committing.
 *
 * Type semantics live here by design: the per-type Soll *effect*
 * ({@see sollEffect()}) AND the credit-gate requirement
 * ({@see gateRequirement()}) are matrices owned by this catalog — declaring
 * a type forces declaring both; the credit service only dispatches on them.
 * The per-type Soll effect matrix is:
 * paid leave credits planned hours (credit_ist), contract suspensions remove the
 * day's Soll (reduce_soll), everything else leaves the balance untouched.
 * `overtime_comp` deliberately stays outside the credit list — its Soll gap is
 * the overtime-balance debit ("Freizeitausgleich").
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Support;

use OCA\ArbeitszeitCheck\AppInfo\Application;
use OCA\ArbeitszeitCheck\Constants;
use OCA\ArbeitszeitCheck\Db\Absence;
use OCA\ArbeitszeitCheck\Db\CustomAbsenceType;
use OCA\ArbeitszeitCheck\Db\CustomAbsenceTypeMapper;
use OCP\IL10N;
use OCP\L10N\IFactory;
use OCP\Server;

final class AbsenceTypeCatalog
{
	/**
	 * Canonical enumeration order — also the UI dropdown order.
	 * `child_sick` sits next to `sick_leave` (same family); `overtime_comp` is
	 * appended after the historical types so existing option order is untouched.
	 * Active custom types render after the built-ins, ordered by code.
	 *
	 * @var list<string>
	 */
	public const ORDER = [
		Absence::TYPE_VACATION,
		Absence::TYPE_SICK_LEAVE,
		Absence::TYPE_CHILD_SICK,
		Absence::TYPE_PERSONAL_LEAVE,
		Absence::TYPE_PARENTAL_LEAVE,
		Absence::TYPE_SPECIAL_LEAVE,
		Absence::TYPE_UNPAID_LEAVE,
		Absence::TYPE_HOME_OFFICE,
		Absence::TYPE_BUSINESS_TRIP,
		Absence::TYPE_OVERTIME_COMP,
	];

	/**
	 * Per-type request-length caps in calendar days.
	 * Missing/null entries fall back to {@see Constants::MAX_ABSENCE_DAYS}.
	 *
	 * @var array<string, int>
	 */
	private const MAX_DAYS = [
		Absence::TYPE_VACATION => 30,
		Absence::TYPE_PERSONAL_LEAVE => 5,
		Absence::TYPE_PARENTAL_LEAVE => 1095, // ~3 years
		Absence::TYPE_SPECIAL_LEAVE => 30,
		Absence::TYPE_OVERTIME_COMP => 30,
	];

	/**
	 * Built-in calendar color families — kept in sync with the JS
	 * `getAbsenceTypeModifierClass` switch in arbeitszeitcheck-main.js.
	 *
	 * @var array<string, string>
	 */
	private const BUILTIN_COLORS = [
		Absence::TYPE_VACATION => 'success',
		Absence::TYPE_SICK_LEAVE => 'error',
		Absence::TYPE_CHILD_SICK => 'info',
		Absence::TYPE_PERSONAL_LEAVE => 'warning',
		Absence::TYPE_PARENTAL_LEAVE => 'warning',
		Absence::TYPE_SPECIAL_LEAVE => 'warning',
		Absence::TYPE_UNPAID_LEAVE => 'warning',
		Absence::TYPE_HOME_OFFICE => 'info',
		Absence::TYPE_BUSINESS_TRIP => 'primary',
		Absence::TYPE_OVERTIME_COMP => 'primary-light',
	];

	/**
	 * Built-in calendar icon names — kept in sync with the JS
	 * `getAbsenceTypeIcon` switch in arbeitszeitcheck-main.js.
	 *
	 * @var array<string, string>
	 */
	private const BUILTIN_ICONS = [
		// Mirrors getAbsenceIconName() in arbeitszeitcheck-main.js exactly —
		// built-ins without an explicit JS branch fall back to 'calendar-off'.
		Absence::TYPE_VACATION => 'calendar-heart',
		Absence::TYPE_SICK_LEAVE => 'circle-alert',
		Absence::TYPE_CHILD_SICK => 'shield-check',
		Absence::TYPE_PERSONAL_LEAVE => 'calendar-off',
		Absence::TYPE_PARENTAL_LEAVE => 'calendar-off',
		Absence::TYPE_SPECIAL_LEAVE => 'calendar-off',
		Absence::TYPE_UNPAID_LEAVE => 'calendar-off',
		Absence::TYPE_HOME_OFFICE => 'users',
		Absence::TYPE_BUSINESS_TRIP => 'activity',
		Absence::TYPE_OVERTIME_COMP => 'coffee',
	];

	/** @var array<string, CustomAbsenceType>|null Request-scoped cache, code => row (incl. inactive). */
	private static ?array $customCache = null;

	private static bool $customLoaded = false;

	/** @return list<string> All valid type keys: built-ins, then every custom code. */
	public static function all(): array
	{
		return array_merge(self::ORDER, array_keys(self::customTypes()));
	}

	/**
	 * Valid for *display/validation of existing records*: built-in or an
	 * existing custom row (even when deactivated — history must keep working).
	 */
	public static function isValid(string $type): bool
	{
		return in_array($type, self::ORDER, true) || isset(self::customTypes()[$type]);
	}

	/**
	 * Valid for *new requests*: built-in or an active custom row.
	 *
	 * `home_office` and `business_trip` remain creatable only while their
	 * legacy-create flags allow it (Workforce Policy Suite Phase 3/5). Once
	 * the respective rollout disables legacy creation the type stays valid
	 * for history but rejects new requests — uniformly, on every create path
	 * that funnels through this catalog.
	 */
	public static function isCreatable(string $type): bool
	{
		if (in_array($type, self::ORDER, true)) {
			if ($type === Absence::TYPE_HOME_OFFICE) {
				return self::legacyFlagEnabled('legacy_home_absence_create_enabled');
			}
			if ($type === Absence::TYPE_BUSINESS_TRIP) {
				return self::legacyFlagEnabled('legacy_trip_absence_create_enabled');
			}
			return true;
		}
		$custom = self::customTypes()[$type] ?? null;
		return $custom !== null && (bool)$custom->getActive();
	}

	/**
	 * Lifecycle metadata for API/UX: a deprecated type renders existing
	 * records but steers users to the replacement (`replacement` in payloads).
	 *
	 * @return array{deprecated: bool, replacement: string|null}
	 */
	public static function lifecycle(string $type): array
	{
		return match ($type) {
			Absence::TYPE_HOME_OFFICE => ['deprecated' => true, 'replacement' => 'work_location_home'],
			Absence::TYPE_BUSINESS_TRIP => ['deprecated' => true, 'replacement' => 'business_trip_booking'],
			default => ['deprecated' => false, 'replacement' => null],
		};
	}

	public static function isDeprecated(string $type): bool
	{
		return self::lifecycle($type)['deprecated'];
	}

	public static function isCustom(string $type): bool
	{
		return str_starts_with($type, CustomAbsenceType::CODE_PREFIX);
	}

	/**
	 * Codes of custom types that are currently active (creatable) — used by
	 * admin matrices that render one row per *active* custom type while the
	 * stored config keeps rows for deactivated ones (reversible off-switch).
	 *
	 * @return list<string>
	 */
	public static function activeCustomTypeCodes(): array
	{
		$codes = [];
		foreach (self::customTypes() as $code => $row) {
			if ((bool)$row->getActive()) {
				$codes[] = $code;
			}
		}
		return $codes;
	}

	/**
	 * Normalizes an event matrix (`{type: {event: bool}}`) against the known
	 * type universe: every built-in plus every catalog custom row — including
	 * deactivated ones — gets a row; unknown/injected codes are dropped
	 * fail-closed. When `$stored` is given, types missing from `$input` keep
	 * their stored row (hidden/inactive custom rows must survive a save —
	 * retention contract, spec C-R9); explicit `false` values still clear.
	 *
	 * @param array<string, mixed> $input
	 * @param list<string> $eventKeys
	 * @param array<string, mixed>|null $stored currently persisted matrix
	 * @return array<string, array<string, bool>>
	 */
	public static function normalizeEventMatrix(array $input, array $eventKeys, ?array $stored = null): array
	{
		$out = [];
		foreach (self::all() as $type) {
			$typeInput = (isset($input[$type]) && is_array($input[$type]))
				? $input[$type]
				: (($stored !== null && isset($stored[$type]) && is_array($stored[$type])) ? $stored[$type] : []);
			foreach ($eventKeys as $eventKey) {
				$v = $typeInput[$eventKey] ?? false;
				$out[$type][$eventKey] = $v === true || $v === 1 || $v === '1' || $v === 'true';
			}
		}
		return $out;
	}

	/**
	 * Fail-closed whitelist of absence types that may be converted into a
	 * sick-leave record (FA-2a). Built-ins only — custom types piggyback on
	 * {@see isConvertibleToSick()}. Sick-family types are the conversion
	 * *target* family and parental leave is a status absence, so neither is
	 * a convertible source.
	 *
	 * @var list<string>
	 */
	public const CONVERTIBLE_TO_SICK_TYPES = [
		Absence::TYPE_VACATION,
		Absence::TYPE_HOME_OFFICE,
		Absence::TYPE_BUSINESS_TRIP,
		Absence::TYPE_PERSONAL_LEAVE,
		Absence::TYPE_SPECIAL_LEAVE,
		Absence::TYPE_UNPAID_LEAVE,
		Absence::TYPE_OVERTIME_COMP,
	];

	/**
	 * Whitelist (not blacklist): a type is convertible to sick leave only
	 * when explicitly listed or a custom type — unknown future types reject
	 * instead of inheriting unverified side effects.
	 */
	public static function isConvertibleToSick(string $type): bool
	{
		return in_array($type, self::CONVERTIBLE_TO_SICK_TYPES, true) || self::isCustom($type);
	}

	/**
	 * Localized display label (canonical Title-Case variant used by selects,
	 * badges, mails, iCal and PDFs).
	 */
	public static function label(IL10N $l, string $type): string
	{
		// Unknown/legacy values fall back to the raw code — the pinned contract
		// of every former `?? $type` map (SubstituteControllerTest). Sensitive
		// masking (sick types → "Absence" in the iCal feed) is done explicitly
		// at the call site, not by this helper.
		return self::labels($l)[$type] ?? $type;
	}

	/**
	 * Localized label for a single type, resolving custom labels against the
	 * current user's language. Falls back to the raw code for unknown values.
	 */
	public static function labelForUser(IL10N $l, string $type): string
	{
		return self::labels($l, self::userLocale())[$type] ?? $type;
	}

	/**
	 * Localized label for an absence workflow status (single authority — same
	 * map the month-closure PDF uses; reports and exports must not diverge).
	 * Unknown/legacy values fall back to the raw code.
	 */
	public static function statusLabel(IL10N $l, string $status): string
	{
		return match ($status) {
			Absence::STATUS_PENDING => $l->t('Pending'),
			Absence::STATUS_SUBSTITUTE_PENDING => $l->t('Substitute pending'),
			Absence::STATUS_SUBSTITUTE_DECLINED => $l->t('Substitute declined'),
			Absence::STATUS_APPROVED => $l->t('Approved'),
			Absence::STATUS_REJECTED => $l->t('Rejected'),
			Absence::STATUS_CANCELLED => $l->t('Cancelled'),
			default => $status,
		};
	}

	/**
	 * Self-contained display label for API payloads (entity summaries have no
	 * IL10N). Built-ins translate through the requester's language; custom
	 * types resolve via their stored locale map. Degrades to the raw code.
	 */
	public static function resolvedLabel(string $type): string
	{
		if (isset(self::customTypes()[$type])) {
			return self::customTypes()[$type]->resolveLabel(self::userLocale());
		}
		try {
			$l = Server::get(IFactory::class)->get(Application::APP_ID);
			$map = self::labels($l, self::userLocale());
			return $map[$type] ?? $type;
		} catch (\Throwable $e) {
			return $type;
		}
	}

	/** @return array<string, string> Ordered map type => localized label, incl. all custom rows. */
	public static function labels(IL10N $l, ?string $locale = null): array
	{
		$locale = $locale ?? self::userLocale();
		$labels = [
			Absence::TYPE_VACATION => $l->t('Vacation'),
			Absence::TYPE_SICK_LEAVE => $l->t('Sick Leave'),
			Absence::TYPE_CHILD_SICK => $l->t('Sick Child'),
			Absence::TYPE_PERSONAL_LEAVE => $l->t('Personal Leave'),
			Absence::TYPE_PARENTAL_LEAVE => $l->t('Parental Leave'),
			Absence::TYPE_SPECIAL_LEAVE => $l->t('Special Leave'),
			Absence::TYPE_UNPAID_LEAVE => $l->t('Unpaid Leave'),
			Absence::TYPE_HOME_OFFICE => $l->t('Home Office'),
			Absence::TYPE_BUSINESS_TRIP => $l->t('Business Trip'),
			Absence::TYPE_OVERTIME_COMP => $l->t('Compensatory Time Off'),
		];
		foreach (self::customTypes() as $code => $custom) {
			$labels[$code] = $custom->resolveLabel($locale);
		}
		return $labels;
	}

	/** @return array<string, string> Ordered map type => localized label for creation selects (creatable types only). */
	public static function creatableLabels(IL10N $l, ?string $locale = null): array
	{
		$labels = self::labels($l, $locale);
		foreach ($labels as $code => $_label) {
			if (!self::isCreatable($code)) {
				unset($labels[$code]);
			}
		}
		return $labels;
	}

	/**
	 * Maximum calendar days allowed for one request of this type.
	 */
	public static function maxCalendarDays(string $type): int
	{
		if (isset(self::MAX_DAYS[$type])) {
			return self::MAX_DAYS[$type];
		}
		$custom = self::customTypes()[$type] ?? null;
		if ($custom !== null && $custom->getMaxDays() > 0) {
			return $custom->getMaxDays();
		}
		return Constants::MAX_ABSENCE_DAYS;
	}

	/**
	 * Soll effects for the flextime balance (the absence-valuation matrix).
	 *
	 * - {@see SOLL_EFFECT_CREDIT_IST}: approved absence adds its planned net
	 *   hours to Ist — the day cannot create Minusstunden (paid leave).
	 * - {@see SOLL_EFFECT_REDUCE_SOLL}: approved absence removes the day's
	 *   planned Soll — neutral balance, no invented paid hours (suspensions).
	 * - {@see SOLL_EFFECT_NONE}: balance untouched — `overtime_comp` keeps its
	 *   Soll gap as the deliberate Freizeitausgleich debit; `home_office` and
	 *   `business_trip` are worked days the employee fills by stamping.
	 */
	public const SOLL_EFFECT_CREDIT_IST = 'credit_ist';
	public const SOLL_EFFECT_REDUCE_SOLL = 'reduce_soll';
	public const SOLL_EFFECT_NONE = 'none';

	/**
	 * Built-in valuation matrix — must cover every entry in {@see ORDER}.
	 * A built-in absent from this map is a programming error (a type shipped
	 * without a Soll decision is exactly how vacation produced Minusstunden):
	 * {@see sollEffect()} fails closed on it, and the exhaustiveness test
	 * blocks the release.
	 *
	 * NONE is an *explicit* decision: overtime_comp keeps its Soll gap as the
	 * Freizeitausgleich debit; home_office / business_trip are worked days the
	 * employee fills by stamping.
	 *
	 * @var array<string, string>
	 */
	private const SOLL_EFFECT_MATRIX = [
		Absence::TYPE_VACATION => self::SOLL_EFFECT_CREDIT_IST,
		Absence::TYPE_SICK_LEAVE => self::SOLL_EFFECT_CREDIT_IST,
		Absence::TYPE_CHILD_SICK => self::SOLL_EFFECT_CREDIT_IST,
		Absence::TYPE_PERSONAL_LEAVE => self::SOLL_EFFECT_CREDIT_IST,
		Absence::TYPE_SPECIAL_LEAVE => self::SOLL_EFFECT_CREDIT_IST,
		Absence::TYPE_UNPAID_LEAVE => self::SOLL_EFFECT_REDUCE_SOLL,
		Absence::TYPE_PARENTAL_LEAVE => self::SOLL_EFFECT_REDUCE_SOLL,
		Absence::TYPE_OVERTIME_COMP => self::SOLL_EFFECT_NONE,
		Absence::TYPE_HOME_OFFICE => self::SOLL_EFFECT_NONE,
		Absence::TYPE_BUSINESS_TRIP => self::SOLL_EFFECT_NONE,
	];

	/**
	 * Per-type Soll effect. Custom types can only join `credit_ist` today
	 * (their `soll_credit` flag); a reduce_soll dimension for custom types is
	 * a deliberate follow-up, not an omission.
	 *
	 * @throws \LogicException when a built-in type has no matrix entry —
	 *         every type in {@see ORDER} must carry an explicit valuation.
	 */
	public static function sollEffect(string $type): string
	{
		if (isset(self::SOLL_EFFECT_MATRIX[$type])) {
			return self::SOLL_EFFECT_MATRIX[$type];
		}
		if (in_array($type, self::ORDER, true)) {
			throw new \LogicException(
				"Absence type '$type' has no SOLL_EFFECT_MATRIX entry — classify it before shipping"
			);
		}
		$custom = self::customTypes()[$type] ?? null;
		return ($custom !== null && (bool)$custom->getSollCredit())
			? self::SOLL_EFFECT_CREDIT_IST
			: self::SOLL_EFFECT_NONE;
	}

	/**
	 * Which admin gate governs a type's planned-hours credit.
	 *
	 * - {@see GATE_LEAVE_EFFECTS}: credits only when `leave_soll_effects` is
	 *   on (default on) — the paid-leave family.
	 * - {@see GATE_SICK_OPTIN}: credits when `leave_soll_effects` OR the
	 *   legacy `paid_absence_planned_hours_credit` opt-in is on — the
	 *   statutory sick family, which can never be default-off (EFZG).
	 * - {@see GATE_NONE}: the type never credits — no gate applies.
	 */
	public const GATE_LEAVE_EFFECTS = 'leave_effects';
	public const GATE_SICK_OPTIN = 'sick_optin';
	public const GATE_NONE = 'none';

	/**
	 * Built-in gate matrix — must cover every entry in {@see ORDER}, same
	 * exhaustiveness contract as {@see SOLL_EFFECT_MATRIX}. A built-in
	 * absent from this map is a declaration error that fails at boot/test.
	 *
	 * @var array<string, string>
	 */
	private const GATE_MATRIX = [
		Absence::TYPE_VACATION => self::GATE_LEAVE_EFFECTS,
		Absence::TYPE_SICK_LEAVE => self::GATE_SICK_OPTIN,
		Absence::TYPE_CHILD_SICK => self::GATE_SICK_OPTIN,
		Absence::TYPE_PERSONAL_LEAVE => self::GATE_LEAVE_EFFECTS,
		Absence::TYPE_SPECIAL_LEAVE => self::GATE_LEAVE_EFFECTS,
		Absence::TYPE_UNPAID_LEAVE => self::GATE_NONE,
		Absence::TYPE_PARENTAL_LEAVE => self::GATE_NONE,
		Absence::TYPE_OVERTIME_COMP => self::GATE_NONE,
		Absence::TYPE_HOME_OFFICE => self::GATE_NONE,
		Absence::TYPE_BUSINESS_TRIP => self::GATE_NONE,
	];

	/**
	 * Per-type credit-gate requirement. Custom types with `soll_credit=1`
	 * bind to the paid-leave gate — their paid flag is explicit admin intent
	 * for paid leave. An unknown creditable type binds to the leave gate
	 * too: fail toward statutory-correct, never toward Minusstunden.
	 *
	 * @throws \LogicException when a built-in type has no matrix entry —
	 *         declaring a type forces declaring its gate.
	 */
	public static function gateRequirement(string $type): string
	{
		if (isset(self::GATE_MATRIX[$type])) {
			return self::GATE_MATRIX[$type];
		}
		if (in_array($type, self::ORDER, true)) {
			throw new \LogicException(
				"Absence type '$type' has no GATE_MATRIX entry — declare its credit gate before shipping"
			);
		}
		return self::sollEffect($type) === self::SOLL_EFFECT_CREDIT_IST
			? self::GATE_LEAVE_EFFECTS
			: self::GATE_NONE;
	}

	/**
	 * Whether the type joins the planned-hours Soll credit when its governing
	 * gate is open. Thin alias for {@see sollEffect()} — unpaid types are
	 * never creditable, they reduce Soll instead.
	 */
	public static function isSollCreditable(string $type): bool
	{
		return self::sollEffect($type) === self::SOLL_EFFECT_CREDIT_IST;
	}

	/**
	 * Calendar color family (maps to the chip CSS classes).
	 */
	public static function color(string $type): string
	{
		if (isset(self::BUILTIN_COLORS[$type])) {
			return self::BUILTIN_COLORS[$type];
		}
		$custom = self::customTypes()[$type] ?? null;
		$color = $custom !== null ? (string)$custom->getColor() : 'warning';
		return in_array($color, CustomAbsenceType::COLORS, true) ? $color : 'warning';
	}

	/**
	 * Calendar icon name.
	 */
	public static function icon(string $type): string
	{
		if (isset(self::BUILTIN_ICONS[$type])) {
			return self::BUILTIN_ICONS[$type];
		}
		$custom = self::customTypes()[$type] ?? null;
		$icon = $custom !== null ? (string)$custom->getIcon() : 'calendar';
		return in_array($icon, CustomAbsenceType::ICONS, true) ? $icon : 'calendar';
	}

	/**
	 * Types counted under "other absences" in user statistics
	 * (everything except vacation and sick_leave, which have own counters).
	 *
	 * @return list<string>
	 */
	public static function statsOtherTypes(): array
	{
		return array_values(array_filter(
			self::all(),
			static fn (string $t): bool => $t !== Absence::TYPE_VACATION && $t !== Absence::TYPE_SICK_LEAVE,
		));
	}

	/**
	 * Invalidates the request-scoped custom-type cache. Must be called by the
	 * admin write path after create/update/deactivate commits, and by tests.
	 */
	public static function resetCustomTypeCache(): void
	{
		self::$customLoaded = false;
		self::$customCache = null;
	}

	/**
	 * @return array<string, CustomAbsenceType> code => row, all custom types incl. inactive.
	 */
	public static function customTypes(): array
	{
		if (self::$customLoaded) {
			return self::$customCache ?? [];
		}
		self::$customLoaded = true;
		self::$customCache = [];
		try {
			$mapper = Server::get(CustomAbsenceTypeMapper::class);
			foreach ($mapper->findAll() as $row) {
				self::$customCache[$row->getCode()] = $row;
			}
		} catch (\Throwable $e) {
			// Table missing (pre-migration), CLI/repair context, or unit tests
			// without a DB — degrade to built-ins only, but leave a trace so a
			// real DB failure after the migration is not invisible.
			self::$customCache = [];
			try {
				Server::get(\Psr\Log\LoggerInterface::class)->warning(
					'ArbeitszeitCheck: custom absence types unavailable — serving built-ins only',
					['exception' => $e->getMessage()],
				);
			} catch (\Throwable) {
				// Logger unavailable in this bootstrap context — nothing more to do.
			}
		}
		return self::$customCache;
	}

	/**
	 * Reads a workforce-suite feature flag. Fails open to the legacy-safe
	 * default (enabled) when the suite config is unavailable — a pre-suite
	 * install must keep legacy create paths working.
	 */
	private static function legacyFlagEnabled(string $flag): bool
	{
		try {
			return Server::get(\OCA\ArbeitszeitCheck\Service\WorkforceSuiteConfig::class)->isEnabled($flag);
		} catch (\Throwable) {
			return true;
		}
	}

	private static function userLocale(): ?string
	{
		try {
			return Server::get(IFactory::class)->getUserLanguage();
		} catch (\Throwable $e) {
			return null;
		}
	}
}
