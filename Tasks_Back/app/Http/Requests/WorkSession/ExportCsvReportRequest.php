<?php

namespace App\Http\Requests\WorkSession;

class ExportCsvReportRequest extends OverviewReportRequest
{
    public const TYPE_DETAILS = 'details';

    public const TYPE_SUMMARY = 'summary';

    public function rules(): array
    {
        // The summary counts whole days, so item filters would be ignored there
        $itemFilter = 'nullable|prohibited_if:type,'.self::TYPE_SUMMARY.'|';

        return parent::rules() + [
            'type' => 'nullable|string|in:'.self::TYPE_DETAILS.','.self::TYPE_SUMMARY,
            'outcome' => $itemFilter.'string|in:done,partial,not_done,pending,unfinished',
            'priority' => $itemFilter.'string|in:low,medium,high,critical',
            'project_id' => $itemFilter.'integer|exists:projects,id',
        ];
    }
}
