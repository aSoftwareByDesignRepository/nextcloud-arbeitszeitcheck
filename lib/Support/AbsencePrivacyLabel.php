<?php

declare(strict_types=1);

/**
 * Privacy-safe absence type label — the single masking rule shared by the
 * iCal team feed and the team-planning peer scope (absence-planning-pack
 * FM-04). Health-related types are masked to a generic localized
 * "Abwesenheit" so peers/feeds learn THAT someone is absent, never WHY.
 *
 * Moved, not copied: both consumers call this; a contract test asserts the
 * feed output stays identical.
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Support;

use OCA\ArbeitszeitCheck\Db\Absence;
use OCP\IL10N;

final class AbsencePrivacyLabel
{
	/**
	 * Health-related types that must never be named on shared surfaces.
	 *
	 * @var list<string>
	 */
	public const MASKED_TYPES = [
		Absence::TYPE_SICK_LEAVE,
		Absence::TYPE_CHILD_SICK,
	];

	public static function label(IL10N $l10n, Absence $absence): string
	{
		$type = (string)$absence->getType();
		if (in_array($type, self::MASKED_TYPES, true)) {
			return $l10n->t('Absence');
		}
		return AbsenceTypeCatalog::label($l10n, $type);
	}
}
