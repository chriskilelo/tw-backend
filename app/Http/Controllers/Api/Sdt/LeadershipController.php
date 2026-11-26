<?php

namespace App\Http\Controllers\Api\Sdt;

use App\Http\Controllers\Concerns\ApiResponds;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Sdt\LeadershipSwitchesRequest;
use App\Models\Ministry;
use App\Services\AdministrationService;
use App\Services\SdtService;
use Illuminate\Http\JsonResponse;

/**
 * K-08, FR-SDT-003 to 006: whether the Acting PS and Designated Deputy
 * switches are on, who holds them, and who may be chosen. Read by the PS
 * dashboard and the Leadership Switches page; the switches themselves
 * stay on ActingPsController and DesignatedDeputyController. A System
 * Administrator names the department (ministry_id); every other actor is
 * pinned to its own, and naming another department answers 404 so its
 * existence is not confirmed. Candidates are listed only for a switch the
 * actor may operate (an Acting PS reads the Acting PS switch without
 * candidates, MinistryPolicy::manageActingPs).
 */
class LeadershipController extends Controller
{
    use ApiResponds;

    public function __construct(private readonly SdtService $sdtService) {}

    public function show(LeadershipSwitchesRequest $request): JsonResponse
    {
        $actor = $request->user();
        $requestedId = $request->validated('ministry_id');

        if (AdministrationService::isSystemAdministrator($actor)) {
            if ($requestedId === null) {
                return $this->respondWithErrors(['Choose a department.'], 422);
            }

            $ministryId = $requestedId;
        } else {
            $ministryId = $actor->ministry_id;

            if ($ministryId === null) {
                return $this->respondWithErrors(['Your account is not in a department.'], 422);
            }

            abort_if($requestedId !== null && $requestedId !== $ministryId, 404);
        }

        $ministry = Ministry::query()->findOrFail($ministryId);
        $switches = $this->sdtService->leadershipSwitches($ministry);

        $canManage = [
            'acting_ps' => $actor->can('manageActingPs', Ministry::class),
            'designated_deputy' => $actor->can('manageDesignatedDeputy', Ministry::class),
        ];

        foreach ($canManage as $switch => $allowed) {
            $switches[$switch]['can_manage'] = $allowed;

            if (! $allowed) {
                $switches[$switch]['candidates'] = [];
            }
        }

        return $this->respondWithData([
            'ministry' => ['id' => $ministry->id, 'name' => $ministry->name],
            ...$switches,
        ]);
    }
}
