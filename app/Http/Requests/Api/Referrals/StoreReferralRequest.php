<?php

namespace App\Http\Requests\Api\Referrals;

use App\Http\Requests\Api\FormRequest;
use Illuminate\Validation\Rule;

/**
 * FR-REF-002: organisation (from the configured registry), contact person,
 * referral date, referral method, reference number, and remarks. The
 * parent inquiry is resolved from the route, never accepted from the body.
 *
 * The organisation must be active and in the attache's own department
 * (FR-REF-001, ISS-023): a retired one is no longer offered, and the plain
 * `exists` rule reads past the ministry global scope. Both get one message,
 * so the endpoint confirms nothing about other departments' registries.
 */
class StoreReferralRequest extends FormRequest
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
            'referral_organisation_id' => [
                'required',
                'uuid',
                Rule::exists('referral_organisations', 'id')
                    ->where('active', true)
                    ->where('ministry_id', $this->user()?->ministry_id),
            ],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'referral_date' => ['required', 'date'],
            'referral_method' => ['nullable', 'string', 'max:100'],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'remarks' => ['nullable', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'referral_organisation_id.exists' => 'Choose an organisation from your department\'s active list.',
        ];
    }
}
