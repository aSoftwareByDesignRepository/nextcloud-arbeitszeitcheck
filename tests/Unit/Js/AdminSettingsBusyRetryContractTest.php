<?php

declare(strict_types=1);

/**
 * Composite admin settings save UX: automatic retry on lock-busy 409 codes,
 * but never on a genuine CAS conflict.
 *
 * @copyright Copyright (c) 2026
 * @license AGPL-3.0-or-later
 */

namespace OCA\ArbeitszeitCheck\Tests\Unit\Js;

use PHPUnit\Framework\TestCase;

class AdminSettingsBusyRetryContractTest extends TestCase
{
	public function testAdminSettingsJsRetriesBusyConflictCodes(): void
	{
		$js = file_get_contents(dirname(__DIR__, 2) . '/../js/admin-settings.js');
		$this->assertNotFalse($js);
		$this->assertStringContainsString('ADMIN_SETTINGS_BUSY', $js);
		$this->assertStringContainsString('VAC_UNIT_MIGRATE_IN_PROGRESS', $js);
		$this->assertStringContainsString('maxBusyRetries', $js);
		$this->assertStringContainsString('settingsBusyRetrying', $js);
		$this->assertStringContainsString('postSave(attempt + 1)', $js);
	}

	public function testAdminSettingsJsDoesNotRetryCasConflict(): void
	{
		$js = file_get_contents(dirname(__DIR__, 2) . '/../js/admin-settings.js');
		$this->assertNotFalse($js);
		$this->assertStringNotContainsString('ADMIN_SETTINGS_CONFLICT: true', $js);
		$this->assertStringContainsString('handleFailurePayload(error.data)', $js);
	}

	public function testAdminSettingsJsAdvancesRevisionTokensAfterSuccessfulSave(): void
	{
		$js = file_get_contents(dirname(__DIR__, 2) . '/../js/admin-settings.js');
		$this->assertNotFalse($js);
		$this->assertStringContainsString("document.getElementById('adminSettingsRevision')", $js);
		$this->assertStringContainsString('adminRevInput.value = data.settings.adminSettingsRevision;', $js);
		$this->assertStringContainsString('breakPolicyRevision', $js);
		$this->assertStringContainsString('workforcePolicyRevision', $js);
	}

	public function testAdminSettingsTemplateExposesHiddenRevisionAndBusyRetryL10n(): void
	{
		$tpl = file_get_contents(dirname(__DIR__, 2) . '/../templates/admin-settings.php');
		$this->assertNotFalse($tpl);
		$this->assertStringContainsString('name="adminSettingsRevision"', $tpl);
		$this->assertStringContainsString('settingsBusyRetrying', $tpl);
		$this->assertStringContainsString('Still busy — trying again', $tpl);
	}

	public function testAdminHolidaysJsSendsAndAdvancesAdminSettingsRevision(): void
	{
		$js = file_get_contents(dirname(__DIR__, 2) . '/../js/admin-holidays.js');
		$this->assertNotFalse($js);
		// Must read the token from DOM/config and include it in both settings POSTs.
		$this->assertStringContainsString('adminSettingsRevisionToken', $js);
		$this->assertStringContainsString('adminSettingsRevision: adminSettingsRevisionToken()', $js);
		// Must advance the token after a successful save.
		$this->assertStringContainsString('advanceAdminSettingsRevision', $js);
		$this->assertStringContainsString("document.getElementById('adminSettingsRevision')", $js);
		$this->assertStringContainsString('data.settings.adminSettingsRevision', $js);
	}

	public function testAdminHolidaysTemplateExposesAdminSettingsRevision(): void
	{
		$tpl = file_get_contents(dirname(__DIR__, 2) . '/../templates/admin-holidays.php');
		$this->assertNotFalse($tpl);
		$this->assertStringContainsString('id="adminSettingsRevision"', $tpl);
		$this->assertStringContainsString("'adminSettingsRevision' => \$adminSettingsRevision", $tpl);
	}
}
