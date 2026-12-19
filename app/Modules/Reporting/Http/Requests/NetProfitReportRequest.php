<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Http\Requests;

final class NetProfitReportRequest extends ReportFilterRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), $this->sectionRules(['invoices', 'wasted_materials', 'expenses']));
    }
}
