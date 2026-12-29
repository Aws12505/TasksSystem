<?php

namespace Tests\Feature\WorkSessions;

use App\Models\User;
use App\Models\WorkSession;
use App\Models\WorkSessionItem;
use App\Services\WorkSession\WorkSessionReportService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ExportCsvTest extends WorkSessionTestCase
{
    private const BASE = '/api/work-sessions/admin/reports';

    private const RANGE = '?start_date=2026-09-01&end_date=2026-09-30';

    private User $admin;

    private User $alice;

    private User $bob;

    private int $projectId;

    /**
     * Alice: 09-10 confirmed (done; partial/critical in a project), 09-11 confirmed (the partial one, done),
     *        09-12 OPEN (1 pending). Bob: 09-10 confirmed (not done). Carol: a confirmed day without items.
     * Admin never started a day.
     */
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-09-15 10:00:00');

        $this->admin = $this->admin(['name' => 'Admin']);
        $this->alice = $this->employee(['name' => 'Alice']);
        $this->bob = $this->employee(['name' => 'Bob']);
        $carol = $this->employee(['name' => 'Carol']);

        $taskId = $this->makeTask($this->alice, 'pending', ['name' => 'Payment page', 'project_name' => 'متجر']);
        $this->projectId = DB::table('projects')->value('id');
        $item = fn (WorkSession $session, array $data) => WorkSessionItem::factory()
            ->create(['work_session_id' => $session->id, 'estimated_minutes' => 30, 'priority' => 'medium', ...$data]);

        $day1 = WorkSession::factory()->confirmed()->onDate('2026-09-10')->create([
            'user_id' => $this->alice->id, 'summary_note' => "Hard day,\n\"very\" long",
            'started_at' => '2026-09-10 06:00:00', 'confirmed_at' => '2026-09-10 22:30:00',
        ]);
        $item($day1, ['title' => 'Emails', 'outcome' => 'done', 'sort_order' => 0]);
        $partial = $item($day1, [
            'title' => 'Build payment', 'task_id' => $taskId, 'priority' => 'critical',
            'outcome' => 'partial', 'outcome_note' => 'ننتظر البنك', 'sort_order' => 1,
        ]);
        $day2 = WorkSession::factory()->confirmed()->onDate('2026-09-11')->create(['user_id' => $this->alice->id]);
        $item($day2, ['title' => 'Build payment again', 'outcome' => 'done', 'carried_from_item_id' => $partial->id]);
        $open = WorkSession::factory()->onDate('2026-09-12')->create(['user_id' => $this->alice->id]);
        $item($open, ['title' => 'Docs']);

        $bobDay = WorkSession::factory()->confirmed()->onDate('2026-09-10')->create(['user_id' => $this->bob->id]);
        $item($bobDay, ['title' => '=HYPERLINK("http://x")', 'outcome' => 'not_done', 'outcome_note' => '-1+1']);

        WorkSession::factory()->confirmed()->onDate('2026-09-10')->create(['user_id' => $carol->id]);
    }

    /** @return array<int, array<string, string>> rows keyed by column name */
    private function csv(string $query = ''): array
    {
        $content = $this->actingAsUser($this->admin)
            ->get(self::BASE.'/export-csv'.self::RANGE.$query)
            ->assertOk()
            ->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);

        $file = fopen('php://memory', 'w+');
        fwrite($file, substr($content, 3));
        rewind($file);
        $header = fgetcsv($file, escape: '');
        $rows = [];
        while ($row = fgetcsv($file, escape: '')) {
            $rows[] = array_combine($header, $row);
        }

        return $rows;
    }

    public function test_details_has_every_item_of_all_users(): void
    {
        config(['app.company_timezone' => 'Asia/Damascus']);
        $rows = $this->csv();

        $this->assertSame(['Alice', 'Alice', 'Alice', 'Bob', 'Carol'], array_column($rows, 'Employee'));
        $this->assertSame([
            'Date' => '2026-09-10',
            'Employee' => 'Alice',
            'Email' => $this->alice->email,
            'Day status' => 'Confirmed',
            'Started at' => '2026-09-10 09:00',
            'Confirmed at' => '2026-09-11 01:30',
            'Day note' => "Hard day,\n\"very\" long",
            'Item' => 'Build payment',
            'Description' => '',
            'Project' => 'متجر',
            'Task' => 'Payment page',
            'Priority' => 'Critical',
            'Estimated minutes' => '30',
            'Result' => 'Partial',
            'Reason / note' => 'ننتظر البنك',
            'Carried from' => '',
            'Moved to a later day' => 'Yes',
        ], [...$rows[1], 'Description' => '']);
        $this->assertSame('2026-09-10', $rows[2]['Carried from']);

        // A day without items is still shown
        $this->assertSame(['', '', ''], [$rows[4]['Item'], $rows[4]['Result'], $rows[4]['Moved to a later day']]);
    }

    public function test_typed_text_cannot_run_as_a_formula(): void
    {
        $bob = $this->csv('&user_ids[]='.$this->bob->id)[0];

        $this->assertSame("'=HYPERLINK(\"http://x\")", $bob['Item']);
        $this->assertSame("'-1+1", $bob['Reason / note']);
    }

    public function test_details_filters(): void
    {
        $titles = fn (string $query) => array_column($this->csv($query), 'Item');

        $this->assertSame(['Build payment'], $titles('&outcome=partial'));
        $this->assertCount(2, $titles('&outcome=unfinished'));
        $this->assertSame(['Emails', 'Build payment again'], $titles('&outcome=done'));
        $this->assertSame(['Build payment'], $titles('&priority=critical'));
        $this->assertSame(['Build payment'], $titles('&project_id='.$this->projectId));
        $this->assertSame([], $titles('&priority=critical&outcome=done'));
        $this->assertCount(1, $titles('&user_ids[]='.$this->bob->id));
        $this->assertSame(['Docs'], $titles('&include_open=1&outcome=pending'));
        $this->assertSame([], $titles('&outcome=pending'));
    }

    public function test_summary_has_every_user(): void
    {
        $rows = $this->csv('&type=summary');

        $this->assertSame(['Admin', 'Alice', 'Bob', 'Carol'], array_column($rows, 'Employee'));
        $this->assertSame(['No', 'Yes', 'Yes', 'Yes'], array_column($rows, 'Started any day'));
        $this->assertSame([
            'Employee' => 'Alice',
            'Email' => $this->alice->email,
            'Started any day' => 'Yes',
            'Days counted' => '2',
            'Items' => '3',
            'Done' => '2',
            'Partial' => '1',
            'Not done' => '0',
            'No result yet' => '0',
            'Completion %' => '83.33',
            'Estimated minutes' => '90',
            'Last day' => '2026-09-11',
            'Carried over' => '1',
            'Important unfinished' => '1',
            'Unconfirmed days' => '1',
            'Unconfirmed dates' => '2026-09-12',
        ], $rows[1]);

        $this->assertSame('3', $this->csv('&type=summary&include_open=1')[1]['Days counted']);
        $this->assertSame(['Bob'], array_column($this->csv('&type=summary&user_ids[]='.$this->bob->id), 'Employee'));
    }

    public function test_file_name_and_type(): void
    {
        $this->actingAsUser($this->admin)
            ->get(self::BASE.'/export-csv'.self::RANGE)
            ->assertDownload('work-sessions-details_2026-09-01_2026-09-30.csv')
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    }

    public function test_unfinished_report_takes_priority_and_project_filters(): void
    {
        $this->actingAsUser($this->admin);
        $url = self::BASE.'/unfinished'.self::RANGE;

        $this->getJson($url)->assertJsonPath('pagination.total', 2);
        $this->getJson($url.'&priority=critical')->assertJsonPath('pagination.total', 1);
        $this->getJson($url.'&project_id='.$this->projectId)->assertJsonPath('data.0.title', 'Build payment')->assertJsonCount(1, 'data');
        $this->getJson($url.'&priority=urgent&project_id=9999')->assertJsonValidationErrors(['priority', 'project_id']);
    }

    public function test_validation_and_access(): void
    {
        $url = self::BASE.'/export-csv'.self::RANGE;
        $this->getJson($url)->assertUnauthorized();

        // Seeing the reports is not enough to export them
        $this->alice->givePermissionTo('view work session reports');
        $this->actingAsUser($this->alice)->getJson($url)->assertForbidden();
        $this->bob->givePermissionTo('export work session reports');
        $this->actingAsUser($this->bob)->getJson($url)->assertOk();

        $this->actingAsUser($this->admin);
        $this->getJson(self::BASE.'/export-csv')->assertJsonValidationErrors(['start_date', 'end_date']);
        $this->getJson($url.'&type=pdf&outcome=x&priority=x&project_id=9999')
            ->assertJsonValidationErrors(['type', 'outcome', 'priority', 'project_id']);
        $this->getJson($url.'&type=summary&outcome=done')->assertJsonValidationErrors('outcome');
    }

    public function test_a_failure_is_a_json_error_not_a_broken_file(): void
    {
        $this->mock(WorkSessionReportService::class)
            ->shouldReceive('detailRows')->andThrow(new \RuntimeException('boom'));

        $this->actingAsUser($this->admin)
            ->getJson(self::BASE.'/export-csv'.self::RANGE)
            ->assertStatus(500)
            ->assertExactJson(['success' => false, 'message' => 'Failed to export work session CSV']);
    }
}
