<?php

declare(strict_types=1);

/**
 * Thrown when two managers decide the same pending time entry or absence concurrently.
 * The loser of the status-guarded write must surface HTTP 409, not
 * silently overwrite the winner's decision.
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Exception;

class ConcurrentDecisionException extends BusinessRuleException
{
	public function __construct(string $message)
	{
		// Reserved for the true pending-race CAS loser (Absence Lifecycle
		// Truth): settled-state denies emit `already_decided`, this race
		// emits `concurrent_decision` — same 409, truthful distinction.
		parent::__construct($message, 'concurrent_decision');
	}
}
