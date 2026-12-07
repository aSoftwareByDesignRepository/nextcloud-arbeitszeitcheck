#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Regenerate l10n/*.js from l10n/*.json (Nextcloud OC.L10N.register format).
 *
 * Usage: php scripts/regenerate-l10n-js.php
 */

$base = __DIR__ . '/../l10n';
$locales = [];
foreach (glob($base . '/*.json') ?: [] as $jsonFile) {
	$locales[] = basename($jsonFile, '.json');
}
sort($locales);

foreach ($locales as $lang) {
	$jsonPath = $base . '/' . $lang . '.json';
	$jsPath = $base . '/' . $lang . '.js';
	if (!is_file($jsonPath)) {
		fwrite(STDERR, "Missing: $jsonPath\n");
		exit(1);
	}
	$cat = json_decode((string)file_get_contents($jsonPath), true, 512, JSON_THROW_ON_ERROR);
	$translations = $cat['translations'] ?? [];
	$pluralForm = $cat['pluralForm'] ?? null;

	$lines = [
		"(function () {'use strict';__azcBootL10n(function (OC) {if (typeof OC !== 'undefined') {OC.L10N.register(\n",
		"\t\"arbeitszeitcheck\",\n",
		"\t{\n",
	];
	$entryLines = [];
	foreach ($translations as $key => $val) {
		$k = json_encode($key, JSON_UNESCAPED_UNICODE);
		if (is_array($val)) {
			$v = json_encode($val, JSON_UNESCAPED_UNICODE);
		} else {
			$v = json_encode((string)$val, JSON_UNESCAPED_UNICODE);
		}
		$entryLines[] = "\t" . $k . ' : ' . $v . ",\n";
	}
	if ($entryLines !== []) {
		$last = array_pop($entryLines);
		$entryLines[] = rtrim($last, ",\n") . "\n";
	}
	$lines = array_merge($lines, $entryLines);
	if ($pluralForm !== null && $pluralForm !== '') {
		$lines[] = "\t},\n";
		$lines[] = "\t" . json_encode($pluralForm) . "\n";
	} else {
		$lines[] = "\t}\n";
	}
	$lines[] = ");\n";
	$lines[] = "}});})();\n";
	file_put_contents($jsPath, implode('', $lines));
	echo "Wrote $jsPath (" . count($translations) . " keys)\n";
}

echo "l10n JS regeneration OK.\n";
