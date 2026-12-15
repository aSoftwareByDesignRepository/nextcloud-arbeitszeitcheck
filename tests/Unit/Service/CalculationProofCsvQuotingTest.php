<?php

declare(strict_types=1);

/**
 * Regression: calculation-proof CSV cells were only formula-sanitized, never
 * structurally quoted — a ';', '"' or newline/CR inside a name (model name,
 * holiday name) broke the row layout of the auditor artefact.
 */

namespace OCA\ArbeitszeitCheck\Tests\Unit\Service;

use OCA\ArbeitszeitCheck\Db\AbsenceMapper;
use OCA\ArbeitszeitCheck\Db\UserWorkingTimeModelMapper;
use OCA\ArbeitszeitCheck\Db\WorkingTimeModelMapper;
use OCA\ArbeitszeitCheck\Service\CalculationProofExportService;
use OCA\ArbeitszeitCheck\Service\HolidayService;
use OCA\ArbeitszeitCheck\Service\OvertimeService;
use OCA\ArbeitszeitCheck\Service\WorkingTimeContractClosureContributor;
use OCA\ArbeitszeitCheck\Service\WorkingTimeModelAssignmentResolver;
use OCP\IConfig;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

final class CalculationProofCsvQuotingTest extends TestCase
{
	public function testDelimiterAndNewlineInNamesAreQuoted(): void
	{
		$userModelMapper = $this->createMock(UserWorkingTimeModelMapper::class);
		$modelMapper = $this->createMock(WorkingTimeModelMapper::class);
		$service = new CalculationProofExportService(
			$this->createMock(OvertimeService::class),
			// Resolver is final — real instance over mocked mappers is enough
			// (buildCsv consumes the prebuilt document only).
			new WorkingTimeModelAssignmentResolver($userModelMapper, $modelMapper),
			$userModelMapper,
			$modelMapper,
			$this->createMock(AbsenceMapper::class),
			$this->createMock(HolidayService::class),
			$this->createMock(IConfig::class),
			$this->createMock(IL10N::class),
		);

		$evilModel = "Foo;Bar\nBaz\rQux\"Q\"";
		$doc = [
			'generated_at' => '2026-01-01T00:00:00+00:00',
			'app_version' => '1.0.0',
			'contract_schema_version' => WorkingTimeContractClosureContributor::CONTRACT_SCHEMA_VERSION,
			'algorithm_version' => 'v1',
			'gap_policy' => 'lenient',
			'user_id' => 'alice',
			'range' => ['from' => '2026-01-01', 'to' => '2026-01-31'],
			'holiday_context' => [
				'state' => 'BE',
				'holidays' => [
					['date' => '2026-01-01', 'name' => "New;Year\nDay"],
				],
			],
			'assignments' => [
				[
					'assignment_id' => 1,
					'model_id' => 2,
					'model_name' => $evilModel,
					'start' => '2026-01-01',
					'end' => null,
					'vacation_days_per_year' => 30,
					'model_inputs' => [
						'type' => 'week',
						'weekly_hours' => 40,
						'daily_hours' => 8,
						'work_days_per_week' => 5,
						'schedule_revision' => 1,
					],
				],
			],
			'soll_segments' => [
				[
					'start' => '2026-01-01',
					'end' => '2026-01-31',
					'model_id' => 2,
					'model_name' => $evilModel,
					'basis' => 'week',
					'hours' => 168.0,
				],
			],
			'totals' => ['overtime_hours' => 1.5],
			'absences' => [],
		];

		$csv = $service->buildCsv($doc);

		// Delimiter + newline + CR + quote inside a name: single quoted field
		// with doubled inner quotes (RFC-4180 style), twice (assignment + soll).
		$expectedCell = '"' . str_replace('"', '""', $evilModel) . '"';
		$this->assertSame(2, substr_count($csv, $expectedCell));
		$this->assertStringContainsString('"New;Year' . "\n" . 'Day"', $csv);

		// Round-trip: every physical CRLF line still parses back to the
		// intended column count for the assignment row's section.
		$lines = explode("\r\n", trim($csv));
		$assignmentLine = null;
		foreach ($lines as $i => $line) {
			if (str_contains($line, $expectedCell)) {
				$assignmentLine = $line;
				break;
			}
		}
		$this->assertNotNull($assignmentLine);
		$parsed = str_getcsv($assignmentLine, ';');
		$this->assertCount(11, $parsed);
		$this->assertSame($evilModel, $parsed[2]);
	}
}
