<?php

namespace Tests\Feature\WorkSessions;

use App\Models\User;
use App\Models\WorkSession;
use App\Models\WorkSessionItem;
use Illuminate\Support\Carbon;

class ReportDetailTest extends WorkSessionTestCase
{
    private const BASE = '/api/work-sessions/admin/reports';

    private const RANGE = '?start_date=2026-09-01&end_date=2026-09-30';

    private User $admin;

    private User $alice;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-09-15 10:00:00');

        $this->admin = $this->admin(['name' => 'Admin']);
        $this->alice = $this->employee(['name' => 'Alice']);
        $this->bob = $this->employee(['name' => 'Bob']);
    }

    /**
     * Alice: 09-10 confirmed (done, partial/critical with a task, not_done/high),
     *        09-11 confirmed (the partial item carried over, done),
     *        09-12 OPEN (1 pending), 09-15 = today OPEN.
     * Bob: nothing.
     */
    private function seedAlice(): WorkSessionItem
    {
        $taskId = $this->makeTask($this->alice, 'pending', ['name' => 'Payment page', 'project_name' => 'Shop']);
        $item = fn (WorkSession $session, array $data) => WorkSessionItem::factory()
            ->create(['work_session_id' => $session->id, 'estimated_minutes' => 30, ...$data]);

        $day1 = WorkSession::factory()->confirmed()->onDate('2026-09-10')->create([
            'user_id' => $this->alice->id, 'summary_note' => 'Hard day', 'started_at' => '2026-09-10 06:00:00',
        ]);
        $item($day1, ['title' => 'Emails', 'outcome' => 'done', 'sort_order' => 0]);
        $partial = $item($day1, [
            'title' => 'Build payment', 'task_id' => $taskId, 'priority' => 'critical',
            'outcome' => 'partial', 'outcome_note' => 'Waiting for the bank', 'sort_order' => 1,
        ]);
        $item($day1, ['title' => 'Call client', 'priority' => 'high', 'outcome' => 'not_done', 'outcome_note' => 'No answer', 'sort_order' => 2]);

        $day2 = WorkSession::factory()->confirmed()->onDate('2026-09-11')->create(['user_id' => $this->alice->id]);
        $item($day2, ['title' => 'Build payment', 'outcome' => 'done', 'carried_from_item_id' => $partial->id]);

        $open = WorkSession::factory()->onDate('2026-09-12')->create(['user_id' => $this->alice->id]);
        $item($open, ['title' => 'Docs']);
        WorkSession::factory()->onDate('2026-09-15')->create(['user_id' => $this->alice->id]);

        return $partial;
    }

    public function test_user_report_lists_days_items_and_reasons(): void
    {
        $this->seedAlice();

        $response = $this->actingAsUser($this->admin)
            ->getJson(self::BASE."/users/{$this->alice->id}".self::RANGE)
            ->assertOk()
            ->assertJsonPath('data.user.name', 'Alice')
            ->assertJsonPath('data.stats.sessions_count', 2)
            ->assertJsonPath('data.stats.items_total', 4)
            ->assertJsonPath('data.stats.completion_pct', 62.5)
            ->assertJsonPath('data.stats.carried_over_count', 1)
            ->assertJsonPath('data.stats.high_priority_unfinished', 2)
            ->assertJsonPath('data.stats.unconfirmed_days_count', 1);

        $sessions = $response->json('data.sessions');
        // Open days are listed too, newest first
        $this->assertSame(['2026-09-15', '2026-09-12', '2026-09-11', '2026-09-10'], array_column($sessions, 'work_date'));

        $day1 = $sessions[3];
        $this->assertSame('Hard day', $day1['summary_note']);
        $this->assertSame('2026-09-10T06:00:00.000000Z', $day1['started_at']);
        $this->assertSame(['Emails', 'Build payment', 'Call client'], array_column($day1['items'], 'title'));
        $this->assertSame('Waiting for the bank', $day1['items'][1]['outcome_note']);
        $this->assertSame('Payment page', $day1['items'][1]['task_name']);
        $this->assertSame('Shop', $day1['items'][1]['project_name']);
        $this->assertNull($day1['items'][1]['carried_from_date']);

        $this->assertTrue($sessions[2]['items'][0]['carried_over']);
        $this->assertSame('2026-09-10', $sessions[2]['items'][0]['carried_from_date']);
    }

    public function test_user_report_numbers_match_the_overview_row(): void
    {
        $this->seedAlice();
        $this->actingAsUser($this->admin);

        foreach (['', '&include_open=1'] as $open) {
            $row = $this->getJson(self::BASE.'/overview'.self::RANGE.$open)->json('data.per_user.0');
            $stats = $this->getJson(self::BASE."/users/{$this->alice->id}".self::RANGE.$open)->json('data.stats');

            foreach ($stats as $key => $value) {
                $this->assertSame($row[$key], $value, $key);
            }
        }
        $this->assertSame(4, $stats['sessions_count']);
        $this->assertSame(1, $stats['pending']);
    }

    public function test_user_report_for_a_user_without_sessions(): void
    {
        $this->actingAsUser($this->admin)
            ->getJson(self::BASE."/users/{$this->bob->id}".self::RANGE)
            ->assertOk()
            ->assertJsonPath('data.stats.sessions_count', 0)
            ->assertJsonPath('data.stats.completion_pct', null)
            ->assertJsonPath('data.stats.unconfirmed_days_count', 0)
            ->assertJsonPath('data.sessions', []);
    }

    public function test_overview_shows_who_needs_attention(): void
    {
        $this->seedAlice();
        // Only an open past day: missing from per_user, but must be visible here
        $carol = $this->employee(['name' => 'Carol']);
        WorkSession::factory()->onDate('2026-09-09')->create(['user_id' => $carol->id]);

        $data = $this->actingAsUser($this->admin)
            ->getJson(self::BASE.'/overview'.self::RANGE)->assertOk()->json('data');

        $this->assertSame(['Alice'], array_column($data['per_user'], 'user_name'));
        $this->assertSame(1, $data['per_user'][0]['carried_over_count']);
        $this->assertSame(2, $data['per_user'][0]['high_priority_unfinished']);
        $this->assertSame(1, $data['per_user'][0]['unconfirmed_days_count']);

        // Today (09-15) is still in progress, so it is not listed
        $unconfirmed = $data['attention']['unconfirmed_days'];
        $this->assertSame(['Alice', 'Carol'], array_column($unconfirmed, 'user_name'));
        $this->assertSame(['2026-09-12'], $unconfirmed[0]['dates']);
        $this->assertSame(1, $unconfirmed[1]['days_count']);
        $this->assertSame(['Admin', 'Bob'], array_column($data['attention']['users_without_sessions'], 'user_name'));

        $filtered = $this->getJson(self::BASE.'/overview'.self::RANGE.'&user_ids[]='.$this->bob->id)->json('data.attention');
        $this->assertSame([], $filtered['unconfirmed_days']);
        $this->assertSame(['Bob'], array_column($filtered['users_without_sessions'], 'user_name'));
    }

    public function test_unfinished_lists_items_with_reasons(): void
    {
        $partial = $this->seedAlice();
        $bobDay = WorkSession::factory()->confirmed()->onDate('2026-09-11')->create(['user_id' => $this->bob->id]);
        WorkSessionItem::factory()->notDone()->create(['work_session_id' => $bobDay->id, 'title' => 'Backup']);

        $this->actingAsUser($this->admin);
        $response = $this->getJson(self::BASE.'/unfinished'.self::RANGE)
            ->assertOk()
            ->assertJsonPath('pagination.total', 3);

        $rows = $response->json('data');
        $this->assertSame(['Backup', 'Build payment', 'Call client'], array_column($rows, 'title'));
        $this->assertSame($partial->id, $rows[1]['id']);
        $this->assertSame('Alice', $rows[1]['user_name']);
        $this->assertSame('2026-09-10', $rows[1]['work_date']);
        $this->assertSame('Waiting for the bank', $rows[1]['outcome_note']);
        $this->assertSame('Shop', $rows[1]['project_name']);
        $this->assertTrue($rows[1]['moved_to_later_day']);
        $this->assertFalse($rows[2]['moved_to_later_day']);

        $this->getJson(self::BASE.'/unfinished'.self::RANGE.'&outcome=partial')->assertJsonPath('pagination.total', 1);
        $this->getJson(self::BASE.'/unfinished'.self::RANGE.'&user_ids[]='.$this->bob->id)->assertJsonPath('pagination.total', 1);
        $this->getJson(self::BASE.'/unfinished'.self::RANGE.'&per_page=2&page=2')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('pagination.last_page', 2);
    }

    public function test_unfinished_leaves_out_open_days_unless_asked(): void
    {
        $open = WorkSession::factory()->onDate('2026-09-12')->create(['user_id' => $this->alice->id]);
        WorkSessionItem::factory()->partial()->create(['work_session_id' => $open->id]);

        $this->actingAsUser($this->admin);
        $this->getJson(self::BASE.'/unfinished'.self::RANGE)->assertJsonPath('pagination.total', 0);
        $this->getJson(self::BASE.'/unfinished'.self::RANGE.'&include_open=1')->assertJsonPath('pagination.total', 1);
    }

    public function test_validation_and_access(): void
    {
        $urls = [self::BASE.'/unfinished', self::BASE."/users/{$this->alice->id}"];

        foreach ($urls as $url) {
            $this->getJson($url.self::RANGE)->assertUnauthorized();
        }

        $this->actingAsUser($this->alice);
        foreach ($urls as $url) {
            $this->getJson($url.self::RANGE)->assertForbidden();
        }

        $this->actingAsUser($this->admin);
        foreach ($urls as $url) {
            $this->getJson($url)->assertJsonValidationErrors(['start_date', 'end_date']);
        }
        $this->getJson(self::BASE.'/unfinished'.self::RANGE.'&outcome=done')->assertJsonValidationErrors('outcome');
        $this->getJson(self::BASE.'/users/999999'.self::RANGE)->assertNotFound();
    }
}
