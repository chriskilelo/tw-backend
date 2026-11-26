<?php

namespace App\Http\Controllers\Api\Sdt;

use App\Http\Controllers\Concerns\ApiResponds;
use App\Http\Controllers\Controller;
use App\Models\KpiTarget;
use App\Services\KpiService;
use App\Support\KpiPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * FR-SDT-016, FR-SDT-017, FR-KPI-011: the HRM&D Officer's dedicated,
 * read-only KPI dashboard and per-attache performance summary. HRM&D
 * Officer only — see KpiPolicy::viewHrmdDashboard()/generateAttacheSummary()
 * and BasePolicy::before()'s FR-SDT-018 restriction (this policy is the
 * only one an HRM&D Officer may reach at all). Every access is
 * audit-logged by App\Services\KpiService (FR-KPI-011 AC1), not here.
 */
class HrmdDashboardController extends Controller
{
    use ApiResponds;

    public function __construct(private readonly KpiService $kpiService) {}

    public function show(Request $request): JsonResponse
    {
        Gate::authorize('viewHrmdDashboard', KpiTarget::class);

        $cycleLabel = $request->string('cycle_label', '')->toString();
        if (! KpiPeriod::isLabel($cycleLabel)) {
            return $this->respondWithErrors(['cycle_label must be a quarter (Q1 2026) or half-year (H1 2026).']);
        }

        return $this->respondWithData($this->kpiService->hrmdDashboard($request->user(), $cycleLabel));
    }

    /**
     * K-02, FR-SDT-017: the attaches the officer may summarise, for the
     * picker. Same gate as the summary itself.
     */
    public function attaches(Request $request): JsonResponse
    {
        Gate::authorize('generateAttacheSummary', KpiTarget::class);

        return $this->respondWithData($this->kpiService->hrmdAttaches($request->user()->ministry_id));
    }

    /**
     * FR-SDT-017: $userId is looked up directly (not implicit route model
     * binding) so a cross-ministry attache id can be rejected with an
     * explicit 404 rather than accidentally resolving via User's own
     * withTrashed() route-binding override (Session 17), which has no
     * ministry awareness at all — same IDOR-guard reasoning as the
     * notification-ownership and report-data-row precedents elsewhere in
     * this codebase. It resolves through KpiService::summarisableAttaches()
     * (the picker's own query), so another department's account, a
     * non-attache or an attache with no mission is 404, never a 500.
     */
    public function attacheSummary(Request $request, string $userId): JsonResponse
    {
        Gate::authorize('generateAttacheSummary', KpiTarget::class);

        $periodLabel = $request->string('period_label', '')->toString();
        if (! KpiPeriod::isLabel($periodLabel)) {
            return $this->respondWithErrors(['period_label must be a quarter (Q1 2026) or half-year (H1 2026).']);
        }

        $officer = $request->user();
        abort_unless(Str::isUuid($userId) && $officer->ministry_id !== null, 404);

        $attache = $this->kpiService->summarisableAttaches($officer->ministry_id)->whereKey($userId)->firstOrFail();

        return $this->respondWithData(
            $this->kpiService->attachePerformanceSummary($officer, $attache, $periodLabel),
        );
    }
}
