<?php

namespace App\Http\Requests\Api\Kpi;

use App\Http\Requests\Api\FormRequest;

/**
 * FR-KPI-001: edits a KPI definition. ministry_id is deliberately not
 * editable, matching UpdateAlertFieldRequest's precedent.
 */
class UpdateKpiDefinitionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'unit' => ['sometimes', 'nullable', 'string', 'max:50'],
            'calculation_method' => ['sometimes', 'string', 'in:auto,manual'],
            'data_source' => ['required_if:calculation_method,auto', 'nullable', 'string', 'max:100'],
            'reporting_frequency' => ['sometimes', 'string', 'max:20'],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * The validated changes, with the data source cleared when the KPI becomes manual: a
     * manual KPI is recorded by hand, so it keeps no source.
     *
     * @return array<string, mixed>
     */
    public function changes(): array
    {
        $changes = $this->validated();
        if (($changes['calculation_method'] ?? null) === 'manual') {
            $changes['data_source'] = null;
        }

        return $changes;
    }
}
