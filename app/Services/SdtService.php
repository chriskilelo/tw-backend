<?php

namespace App\Services;

use App\Enums\AlertStatus;
use App\Enums\InquiryStatus;
use App\Models\Alert;
use App\Models\Directive;
use App\Models\Inquiry;
use App\Models\Ministry;
use App\Models\Mission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * CLAUDE.md Section 11 / FR-SDT-001, FR-SDT-004 to 006: PS dashboard
 * aggregation and Acting PS activation/deactivation. The HQ Officer
 * workspace (FR-SDT-012 to 015) is App\Services\HqWorkspaceService.
 *
 * psDashboard() relies entirely on the automatic ministry-scoping global
 * scope (App\Models\Scopes\MinistryScope, bound by the ministry.scope route
 * middleware) rather than filtering by ministry_id explicitly — the same
 * pattern AlertController/InquiryController already use. It must only ever
 * be reached from a route inside the ministry.scope middleware group.
 */
class SdtService
{
    /** @var list<string> Inquiries waiting on the department: received, in progress or awaiting an outside reply. */
    private const PENDING_INQUIRY_STATUSES = [
        InquiryStatus::Received->value,
        InquiryStatus::InProgress->value,
        InquiryStatus::PendingExternalResponse->value,
    ];

    /** How many items each PS dashboard list shows; the counts cover the rest. */
    private const DASHBOARD_LIST_LIMIT = 10;

    public function __construct(
        private readonly AuditService $auditService,
        private readonly NotificationService $notificationService,
    ) {}

    /**
     * FR-SDT-001: consolidated PS dashboard — unacknowledged alerts,
     * pending inquiries, and this week's directive summary.
     *
     * @return array<string, mixed>
     */
    public function psDashboard(): array
    {
        $pending = Inquiry::query()->whereIn('status', self::PENDING_INQUIRY_STATUSES);

        return [
            'unacknowledged_alerts_count' => Alert::query()
                ->where('status', '!=', AlertStatus::Acknowledged->value)
                ->count(),
            'pending_inquiries_count' => (clone $pending)->count(),
            // ISS-014: the items themselves, not only the count. No inquirer details (LEG-001).
            'pending_inquiries' => $pending->with('mission')->latest()->limit(self::DASHBOARD_LIST_LIMIT)->get()
                ->map(fn (Inquiry $inquiry): array => [
                    'id' => $inquiry->id,
                    'reference_number' => $inquiry->reference_number,
                    'category' => $inquiry->category,
                    'status' => $inquiry->status->value,
                    'mission' => $this->missionRef($inquiry->mission),
                    'created_at' => $inquiry->created_at?->toIso8601String(),
                ])->all(),
            'directive_summary_this_week' => $this->directiveSummaryForWeek(),
        ];
    }

    /**
     * @return array{id: string, name: string, host_country: string}|null
     */
    private function missionRef(?Mission $mission): ?array
    {
        return $mission === null ? null : ['id' => $mission->id, 'name' => $mission->name, 'host_country' => $mission->host_country];
    }

    /**
     * FR-SDT-004 to 006, BR-023: activates $target as Acting PS by swapping
     * their role to the Acting PS role — which already carries the
     * near-identical Ministry PS permission set (PermissionCatalogueService)
     * — preserving their standing role to revert to on deactivation.
     * Eligibility is governed by ministry membership, not job title:
     * CLAUDE.md's users table has no title/position column to distinguish
     * "Secretary for Trade" from any other ministry user, mirroring
     * AlertService::activateDesignatedDeputy()'s precedent.
     */
    public function activateActingPs(User $activator, User $target): void
    {
        if ($target->ministry_id === null) {
            throw new InvalidArgumentException('The Acting PS must be an account in a department.');
        }

        // ADR-006: every activator except a System Administrator is pinned to
        // its own department (the PS, and now the Ministry Administrator).
        if (! AdministrationService::isSystemAdministrator($activator) && $activator->ministry_id !== $target->ministry_id) {
            throw new InvalidArgumentException('The Acting PS candidate must belong to your own department.');
        }

        if (in_array($target->role?->name, ['Ministry PS', 'Acting PS'], true)) {
            throw new InvalidArgumentException('This person is already the PS or Acting PS.');
        }

        $ministry = Ministry::query()->findOrFail($target->ministry_id);

        if ($ministry->acting_ps_active) {
            throw new InvalidArgumentException('An Acting PS is already active in this department. Deactivate them before activating someone else.');
        }

        $actingPsRole = Role::query()->where('name', 'Acting PS')->firstOrFail();

        DB::transaction(function () use ($target, $ministry, $actingPsRole): void {
            $target->forceFill([
                'acting_ps_original_role_id' => $target->role_id,
                'role_id' => $actingPsRole->id,
            ])->save();

            $ministry->forceFill([
                'acting_ps_user_id' => $target->id,
                'acting_ps_active' => true,
            ])->save();
        });

        $this->auditService->record(
            $activator,
            'acting_ps.activated',
            'ministry',
            $ministry->id,
            ['assumed_user_id' => $target->id],
            null,
            $ministry->id,
        );

        $this->notificationService->notify(
            $target,
            'acting_ps_activated',
            "{$activator->full_name} made you Acting PS of {$ministry->name}. You have the PS's dashboards and authority until the assignment ends.",
            '/sdt/ps-dashboard',
        );
    }

    /**
     * FR-SDT-006: reverts the currently active Acting PS to their standing
     * role and clears the ministry's assignment.
     */
    public function deactivateActingPs(User $activator, Ministry $ministry): void
    {
        if (! AdministrationService::isSystemAdministrator($activator) && $activator->ministry_id !== $ministry->id) {
            throw new InvalidArgumentException('You can only manage the Acting PS of your own department.');
        }

        if (! $ministry->acting_ps_active || $ministry->acting_ps_user_id === null) {
            throw new InvalidArgumentException('No Acting PS is currently active in this department.');
        }

        $target = User::query()->findOrFail($ministry->acting_ps_user_id);

        DB::transaction(function () use ($target, $ministry): void {
            $target->forceFill([
                'role_id' => $target->acting_ps_original_role_id ?? $target->role_id,
                'acting_ps_original_role_id' => null,
            ])->save();

            $ministry->forceFill([
                'acting_ps_user_id' => null,
                'acting_ps_active' => false,
            ])->save();
        });

        $this->auditService->record(
            $activator,
            'acting_ps.deactivated',
            'ministry',
            $ministry->id,
            ['reverted_user_id' => $target->id],
            null,
            $ministry->id,
        );

        $this->notificationService->notify(
            $target,
            'acting_ps_deactivated',
            "Your Acting PS assignment for {$ministry->name} has ended, and you are back in your own role.",
            '/dashboard',
        );
    }

    /**
     * CLAUDE.md Section 8 reporting calendar week boundary (calendar week,
     * not fiscal — FR-SDT-001 only asks for "this week").
     *
     * @return array<string, mixed>
     */
    private function directiveSummaryForWeek(): array
    {
        $start = Carbon::now()->startOfWeek();
        $end = Carbon::now()->endOfWeek();

        $directives = Directive::query()->with('mission')->whereBetween('created_at', [$start, $end])->latest()->get();

        return [
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
            'total' => $directives->count(),
            'by_status' => $directives->groupBy(fn (Directive $directive) => $directive->status->value)->map->count(),
            'directives' => $directives->take(self::DASHBOARD_LIST_LIMIT)
                ->map(fn (Directive $directive): array => [
                    'id' => $directive->id,
                    'description' => $directive->description,
                    'status' => $directive->status->value,
                    'mission' => $this->missionRef($directive->mission),
                    'target_completion_date' => $directive->target_completion_date?->toDateString(),
                    'created_at' => $directive->created_at?->toIso8601String(),
                ])->values()->all(),
        ];
    }
}
