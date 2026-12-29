<?php

namespace App\Http\Requests\WorkSession;

class UnfinishedReportRequest extends OverviewReportRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            'outcome' => 'nullable|string|in:partial,not_done',
            'priority' => 'nullable|string|in:low,medium,high,critical',
            'project_id' => 'nullable|integer|exists:projects,id',
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
        ];
    }
}
