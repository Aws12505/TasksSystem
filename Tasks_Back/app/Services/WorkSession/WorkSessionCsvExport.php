<?php

namespace App\Services\WorkSession;

use Carbon\Carbon;

/**
 * Writes the work session reports as CSV files that open correctly in Excel.
 */
class WorkSessionCsvExport
{
    private const DETAILS_HEADER = [
        'Date', 'Employee', 'Email', 'Day status', 'Started at', 'Confirmed at', 'Day note',
        'Item', 'Description', 'Project', 'Task', 'Priority', 'Estimated minutes',
        'Result', 'Reason / note', 'Carried from', 'Moved to a later day',
    ];

    private const SUMMARY_HEADER = [
        'Employee', 'Email', 'Started any day', 'Days counted', 'Items', 'Done', 'Partial', 'Not done',
        'No result yet', 'Completion %', 'Estimated minutes', 'Last day', 'Carried over',
        'Important unfinished', 'Unconfirmed days', 'Unconfirmed dates',
    ];

    private const OUTCOMES = [
        'done' => 'Done',
        'partial' => 'Partial',
        'not_done' => 'Not done',
        'pending' => 'No result yet',
    ];

    public function __construct(private readonly WorkSessionReportService $reports) {}

    /**
     * One row per item. A day without items gets one row, unless items are filtered.
     *
     * @param  int[]  $userIds  empty = all users
     * @param  array{outcome?:?string,priority?:?string,project_id?:int|string|null}  $itemFilters
     * @return resource
     */
    public function details(string $start, string $end, array $userIds, bool $includeOpen, array $itemFilters)
    {
        $file = $this->open(self::DETAILS_HEADER);

        foreach ($this->reports->detailRows($start, $end, $userIds, $includeOpen, $itemFilters) as $row) {
            $this->write($file, [
                substr($row->work_date, 0, 10),
                $row->user_name,
                $row->email,
                $row->status === 'confirmed' ? 'Confirmed' : 'Not confirmed',
                $this->companyTime($row->started_at),
                $this->companyTime($row->confirmed_at),
                $row->summary_note,
                $row->title,
                $row->description,
                $row->project_name,
                $row->task_name,
                $row->priority === null ? null : ucfirst($row->priority),
                $row->estimated_minutes,
                self::OUTCOMES[$row->outcome] ?? null,
                $row->outcome_note,
                $row->carried_from_date === null ? null : substr($row->carried_from_date, 0, 10),
                $row->item_id === null ? null : ($row->moved_to_later_day ? 'Yes' : 'No'),
            ]);
        }

        return $file;
    }

    /**
     * One row per user, including users who never started a day.
     *
     * @param  int[]  $userIds  empty = all users
     * @return resource
     */
    public function summary(string $start, string $end, array $userIds, bool $includeOpen)
    {
        $file = $this->open(self::SUMMARY_HEADER);

        foreach ($this->reports->allUsersSummary($start, $end, $userIds, $includeOpen) as $row) {
            $this->write($file, [
                $row['user_name'],
                $row['email'],
                $row['started_any_day'] ? 'Yes' : 'No',
                $row['sessions_count'],
                $row['items_total'],
                $row['done'],
                $row['partial'],
                $row['not_done'],
                $row['pending'],
                $row['completion_pct'],
                $row['estimated_minutes_total'],
                $row['last_work_date'],
                $row['carried_over_count'],
                $row['high_priority_unfinished'],
                $row['unconfirmed_days_count'],
                implode(', ', $row['unconfirmed_dates']),
            ]);
        }

        return $file;
    }

    /** @return resource */
    private function open(array $header)
    {
        // Kept in memory up to 2 MB, then PHP moves it to a temporary file
        $file = fopen('php://temp', 'w+');
        // Excel needs the BOM to read Arabic and other non-English text
        fwrite($file, "\xEF\xBB\xBF");
        $this->write($file, $header);

        return $file;
    }

    /** @param  resource  $file */
    private function write($file, array $cells): void
    {
        fputcsv($file, array_map($this->safeCell(...), $cells), escape: '');
    }

    /** Text typed by users must not run as a formula when the file is opened. */
    private function safeCell(mixed $value): mixed
    {
        return is_string($value) && preg_match('/^\s*[=+\-@]/', $value) ? "'".$value : $value;
    }

    private function companyTime(?string $utc): ?string
    {
        return $utc === null
            ? null
            : Carbon::parse($utc, 'UTC')->setTimezone(config('app.company_timezone', 'UTC'))->format('Y-m-d H:i');
    }
}
