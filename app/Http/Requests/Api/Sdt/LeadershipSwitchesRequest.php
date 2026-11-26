<?php

namespace App\Http\Requests\Api\Sdt;

use App\Http\Requests\Api\FormRequest;
use App\Models\Ministry;

/**
 * K-08, FR-SDT-003 to 006: reading a department's leadership switches.
 * Open to whoever may operate at least one of them (MinistryPolicy:
 * manageActingPs or manageDesignatedDeputy), checked before validation so
 * any other role gets 403 whatever it sends. A System Administrator names
 * the department; everyone else reads their own.
 */
class LeadershipSwitchesRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null
            && ($user->can('manageActingPs', Ministry::class) || $user->can('manageDesignatedDeputy', Ministry::class));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'ministry_id' => ['sometimes', 'uuid'],
        ];
    }
}
