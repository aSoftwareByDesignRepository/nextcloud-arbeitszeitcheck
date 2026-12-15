<?php

declare(strict_types=1);

/**
 * Header-injection guard for display names used in mail headers
 * (To/From display names, subjects). CR/LF inside a name would let a
 * crafted display name smuggle extra headers (e.g. a forged Bcc) into
 * the message envelope — neutralize line breaks locally before the name
 * reaches IMailer, instead of relying on the transport to reject them.
 */

namespace OCA\ArbeitszeitCheck\Support;

final class MailHeaderSanitizer
{
	public static function displayName(string $value): string
	{
		$clean = str_replace(["\r\n", "\r", "\n"], ' ', $value);
		return trim((string)preg_replace('/\s{2,}/', ' ', $clean));
	}
}
