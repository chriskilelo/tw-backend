<?php

namespace App\Services;

use App\Enums\AlertStatus;
use App\Enums\UserStatus;
use App\Models\Alert;
use App\Models\AlertFeedback;
use App\Models\AlertVersion;
use App\Models\AuditLog;
use App\Models\Ministry;
use App\Models\User;
use App\Policies\AlertPolicy;
use App\Support\HqPortfolio;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * CLAUDE.md Section 11 / FR-ALERT-002 to 013, FR-SDT-003: business logic for
 * the Intelligence Alert Engine. Alert\Http\Controllers\Api\Alerts\AlertController
 * stays thin and delegates every mutation here.
 */
class AlertService
{
    /**
     * FR-SDT-003, FR-ALERT-008: who may be switched on as the department's
     * Designated Deputy — the people who can act on the alerts routed to
     * them (AlertPolicy::isAlertRecipient()): an HQ trade officer, or an
     * account holding the Designated Deputy role. A director or an attache
     * would receive alerts they cannot acknowledge, and an administrator
     * never sees operational records (BR-025).
     *
     * @var array<int, string>
     */
    public const array DESIGNATED_DEPUTY_ELIGIBLE_ROLES = ['Ministry HQ Officer', 'Designated Deputy'];

    /** FR-ALERT-007 AC1: the audit action that records a delegation and its note. */
    public const string DELEGATION_AUDIT_ACTION = 'alert.delegated';

    public function __construct(
        private readonly NotificationService $notificationService,
        private readonly AuditService $auditService,
    ) {}

    /**
     * @param  array<string, mixed>  $data  Already validated by StoreAlertRequest
     *                                      against the configured field schema (BR-011).
     */
    public function submitAlert(array $data, User $submitter): Alert
    {
        return DB::transaction(function () use ($data, $submitter) {
            $alert = Alert::create([
                'ministry_id' => $submitter->ministry_id,
                'mission_id' => $submitter->mission_id,
                'submitted_by_user_id' => $submitter->id,
                'reference_number' => $this->generateReferenceNumber(),
                'country' => $data['country'],
                'sector' => $data['sector'] ?? null,
                'product_category' => $data['product_category'] ?? null,
                'product_description' => $data['product_description'] ?? null,
                'intelligence_type' => $data['intelligence_type'],
                'intelligence_source' => $data['intelligence_source'] ?? null,
                'urgency' => $data['urgency'] ?? null,
                'confidence_rating' => $data['confidence_rating'] ?? null,
                'tags' => $data['tags'] ?? null,
                'status' => AlertStatus::New,
            ]);

            $this->routeAlert($alert);

            return $alert;
        });
    }

    /**
     * @param  array<string, mixed>  $data  Already validated by UpdateAlertRequest.
     */
    public function editAlert(Alert $alert, array $data, User $editor): void
    {
        DB::transaction(function () use ($alert, $data, $editor): void {
            AlertVersion::create([
                'alert_id' => $alert->id,
                'snapshot' => $alert->getAttributes(),
                'edited_by_user_id' => $editor->id,
            ]);

            $alert->forceFill(array_intersect_key($data, array_flip(AlertVersion::CONTENT_FIELDS)))->save();
        });

        $this->notifyPreviouslyInvolvedHqUsers($alert, $editor);
    }

    /**
     * @param  array<int, string>  $userIds  FR-ALERT-007 allows delegating to
     *                                       multiple users, but alerts carries a
     *                                       single assigned_to_user_id column
     *                                       (CLAUDE.md Section 6); the first id
     *                                       is persisted as the primary
     *                                       assignee, every id is notified.
     *
     * FR-ALERT-007 AC1: the delegation is logged with the delegating user,
     * the delegates, the note and the time (an alert.delegated audit row,
     * which latestDelegation() reads back), and each delegate's
     * notification carries the note.
     */
    public function delegateAlert(Alert $alert, array $userIds, User $ps, ?string $note = null): void
    {
        if ($userIds === []) {
            throw new InvalidArgumentException('At least one delegate user id is required.');
        }

        $note = $note === null || trim($note) === '' ? null : trim($note);

        $alert->forceFill([
            'assigned_to_user_id' => $userIds[0],
            'status' => AlertStatus::Assigned,
        ])->save();

        $this->auditService->record(
            $ps,
            self::DELEGATION_AUDIT_ACTION,
            Alert::class,
            $alert->id,
            ['delegate_user_ids' => array_values($userIds), 'note' => $note],
            null,
            $alert->ministry_id,
        );

        $message = "Alert {$alert->reference_number} has been delegated to you by {$ps->full_name}.";
        if ($note !== null) {
            $message .= " Note: “{$note}”";
        }

        foreach (User::query()->whereIn('id', $userIds)->get() as $delegate) {
            $this->notificationService->notify(
                $delegate,
                'alert_routed',
                $message,
                "/alerts/{$alert->id}",
            );
        }
    }

    /**
     * FR-ALERT-009. Idempotent: the row is re-read under FOR UPDATE, so a
     * repeated or concurrent acknowledgement (a double click in the HQ
     * workspace, two tabs) changes nothing and does not notify the attache
     * twice.
     *
     * @return bool Whether this call acknowledged the alert.
     */
    public function acknowledgeAlert(Alert $alert, User $recipient): bool
    {
        $acknowledged = DB::transaction(function () use ($alert): bool {
            $locked = Alert::query()->withoutGlobalScopes()->whereKey($alert->id)->lockForUpdate()->firstOrFail();
            $alert->setRawAttributes($locked->getAttributes(), true);

            if ($alert->status === AlertStatus::Acknowledged) {
                return false;
            }

            $alert->forceFill(['status' => AlertStatus::Acknowledged])->save();

            return true;
        });

        if (! $acknowledged) {
            return false;
        }

        $submitter = $alert->submittedBy;

        if ($submitter !== null) {
            $this->notificationService->notify(
                $submitter,
                'alert_acknowledged',
                "Alert {$alert->reference_number} has been acknowledged by {$recipient->full_name}.",
                "/alerts/{$alert->id}",
            );
        }

        return true;
    }

    public function postFeedback(Alert $alert, string $content, User $poster): AlertFeedback
    {
        $feedback = AlertFeedback::create([
            'alert_id' => $alert->id,
            'posted_by_user_id' => $poster->id,
            'content' => $content,
        ]);

        $submitter = $alert->submittedBy;

        if ($submitter !== null && $submitter->id !== $poster->id) {
            $this->notificationService->notify(
                $submitter,
                'alert_feedback_posted',
                "New feedback has been posted on alert {$alert->reference_number}.",
                "/alerts/{$alert->id}",
            );
        }

        return $feedback;
    }

    /**
     * FR-ALERT-007: the alert's most recent delegation, from its audit row:
     * who delegated it and when, to whom, and the note. Names survive a
     * later deactivation (withTrashed, BR-002). Null when it was never
     * delegated. AlertDetailResource decides who may see it.
     *
     * @return array{delegated_by: array{id: string, full_name: string}|null, delegated_at: string|null, note: string|null, delegates: array<int, array{id: string, full_name: string}>}|null
     */
    public function latestDelegation(Alert $alert): ?array
    {
        $entry = AuditLog::query()
            ->where('action', self::DELEGATION_AUDIT_ACTION)
            ->where('affected_entity_type', Alert::class)
            ->where('affected_entity_id', $alert->id)
            ->latest('created_at')
            ->orderByDesc('id')
            ->first();

        if ($entry === null) {
            return null;
        }

        $delegateIds = array_values(array_filter((array) ($entry->changes['delegate_user_ids'] ?? []), 'is_string'));
        $people = User::withTrashed()->whereIn('id', [...$delegateIds, $entry->user_id])->get(['id', 'full_name'])->keyBy('id');
        $person = fn (?string $id): ?array => $id !== null && $people->has($id)
            ? ['id' => $id, 'full_name' => $people[$id]->full_name]
            : null;

        return [
            'delegated_by' => $person($entry->user_id),
            'delegated_at' => $entry->created_at?->toIso8601String(),
            'note' => is_string($entry->changes['note'] ?? null) ? $entry->changes['note'] : null,
            'delegates' => array_values(array_filter(array_map($person, $delegateIds))),
        ];
    }

    /**
     * FR-ALERT-007, FR-SDT-002: everyone an alert may be delegated to — the
     * active directors and HQ trade officers of the alert's own department
     * (AlertPolicy::DELEGATE_ROLES). DelegateAlertRequest validates against
     * this same query, so the picker never offers someone the server would
     * refuse.
     *
     * @return Builder<User>
     */
    public function eligibleDelegates(Alert $alert): Builder
    {
        return User::query()
            ->where('ministry_id', $alert->ministry_id)
            ->where('status', UserStatus::Active->value)
            ->whereHas('role', fn (Builder $query) => $query->whereIn('name', AlertPolicy::DELEGATE_ROLES));
    }

    /**
     * K-02: the delegation picker's list. An HQ officer whose portfolio
     * covers the alert is flagged (FR-SDT-012), using HqPortfolio's own
     * rule, so the PS sees who already follows that market. No contact
     * details are returned.
     *
     * @return array<int, array{id: string, full_name: string, role: array{name: string|null}, in_portfolio: bool, is_assignee: bool}>
     */
    public function delegateCandidates(Alert $alert): array
    {
        return $this->eligibleDelegates($alert)
            ->with('role')
            ->orderBy('full_name')
            ->get()
            ->map(fn (User $candidate): array => [
                'id' => $candidate->id,
                'full_name' => $candidate->full_name,
                'role' => ['name' => $candidate->role?->name],
                'in_portfolio' => $this->portfolioCoversAlert($candidate, $alert),
                'is_assignee' => $alert->assigned_to_user_id === $candidate->id,
            ])
            ->all();
    }

    /**
     * FR-SDT-003: the active accounts of a department that may be switched
     * on as its Designated Deputy (DESIGNATED_DEPUTY_ELIGIBLE_ROLES).
     *
     * @return Builder<User>
     */
    public function designatedDeputyCandidates(string $ministryId): Builder
    {
        return User::query()
            ->where('ministry_id', $ministryId)
            ->where('status', UserStatus::Active->value)
            ->whereHas('role', fn (Builder $query) => $query->whereIn('name', self::DESIGNATED_DEPUTY_ELIGIBLE_ROLES));
    }

    /**
     * FR-SDT-003, FR-ALERT-008: the deputy must be an active HQ trade
     * officer or Designated Deputy account (DESIGNATED_DEPUTY_ELIGIBLE_ROLES).
     * ADR-006: the activator may be the department's PS, Acting PS or
     * Ministry Administrator (all pinned to their own department), or a
     * System Administrator (any department).
     */
    public function activateDesignatedDeputy(User $activator, User $deputy): void
    {
        if ($deputy->ministry_id === null) {
            throw new InvalidArgumentException('The designated deputy must be an active account in a department.');
        }

        if (! AdministrationService::isSystemAdministrator($activator) && $deputy->ministry_id !== $activator->ministry_id) {
            throw new InvalidArgumentException('The designated deputy must belong to your own department.');
        }

        if (! $this->designatedDeputyCandidates($deputy->ministry_id)->whereKey($deputy->id)->exists()) {
            throw new InvalidArgumentException('The designated deputy must be an active HQ trade officer or Designated Deputy of the department.');
        }

        Ministry::query()->whereKey($deputy->ministry_id)->update([
            'designated_deputy_user_id' => $deputy->id,
            'designated_deputy_active' => true,
        ]);

        $this->auditService->record($activator, 'designated_deputy.activated', 'ministry', $deputy->ministry_id, ['deputy_user_id' => $deputy->id], null, $deputy->ministry_id);

        $ministryName = Ministry::query()->whereKey($deputy->ministry_id)->value('name');
        $this->notificationService->notify(
            $deputy,
            'designated_deputy_activated',
            "{$activator->full_name} made you the Designated Deputy for {$ministryName}. New alerts come to you instead of the PS until this ends.",
            '/alerts',
        );
    }

    /**
     * FR-SDT-003: switches the fallback off; alerts route to the PS again.
     */
    public function deactivateDesignatedDeputy(User $activator, Ministry $ministry): void
    {
        if (! AdministrationService::isSystemAdministrator($activator) && $ministry->id !== $activator->ministry_id) {
            throw new InvalidArgumentException('You can only manage the Designated Deputy of your own department.');
        }

        if (! $ministry->designated_deputy_active) {
            throw new InvalidArgumentException('No Designated Deputy is currently active for this department.');
        }

        $previousDeputyId = $ministry->designated_deputy_user_id;

        $ministry->forceFill([
            'designated_deputy_user_id' => null,
            'designated_deputy_active' => false,
        ])->save();

        $this->auditService->record($activator, 'designated_deputy.deactivated', 'ministry', $ministry->id, ['deputy_user_id' => $previousDeputyId], null, $ministry->id);

        $previousDeputy = $previousDeputyId !== null ? User::query()->find($previousDeputyId) : null;
        if ($previousDeputy !== null) {
            $this->notificationService->notify(
                $previousDeputy,
                'designated_deputy_deactivated',
                "Your Designated Deputy role for {$ministry->name} has ended. New alerts go to the PS again.",
                '/alerts',
            );
        }
    }

    /**
     * FR-ALERT-005, BR-012: routes to the ministry's active Designated
     * Deputy (FR-ALERT-008) when one is active, otherwise to the ministry's
     * Ministry PS. No notification is dispatched if neither is found.
     */
    private function routeAlert(Alert $alert): void
    {
        $recipient = $this->resolveRoutingRecipient($alert);

        if ($recipient === null) {
            return;
        }

        $this->notificationService->notify(
            $recipient,
            'alert_routed',
            "A new alert ({$alert->reference_number}) has been routed to you.",
            "/alerts/{$alert->id}",
        );
    }

    private function resolveRoutingRecipient(Alert $alert): ?User
    {
        $ministry = Ministry::query()->find($alert->ministry_id);

        // A deputy whose account has since been deactivated (soft-deleted)
        // or locked cannot act, so the alert falls back to the PS rather
        // than reaching nobody.
        $deputy = $ministry?->designated_deputy_active ? $ministry->designatedDeputy : null;

        if ($deputy !== null && $deputy->status === UserStatus::Active) {
            return $deputy;
        }

        return User::query()
            ->where('ministry_id', $alert->ministry_id)
            ->whereHas('role', fn ($query) => $query->where('name', 'Ministry PS'))
            ->first();
    }

    private function notifyPreviouslyInvolvedHqUsers(Alert $alert, User $editor): void
    {
        $recipientIds = $alert->feedback()->pluck('posted_by_user_id');

        if ($alert->assigned_to_user_id !== null) {
            $recipientIds->push($alert->assigned_to_user_id);
        }

        $recipients = User::query()
            ->whereIn('id', $recipientIds->unique())
            ->where('id', '!=', $editor->id)
            ->get();

        foreach ($recipients as $recipient) {
            $this->notificationService->notify(
                $recipient,
                'alert_edited',
                "Alert {$alert->reference_number} has been edited by {$editor->full_name}.",
                "/alerts/{$alert->id}",
            );
        }
    }

    /**
     * Whether an HQ officer's portfolio covers the alert. HqPortfolio is the
     * only place that decides membership, so its query rule is reused.
     */
    private function portfolioCoversAlert(User $candidate, Alert $alert): bool
    {
        if ($candidate->role?->name !== 'Ministry HQ Officer') {
            return false;
        }

        $portfolio = HqPortfolio::forUser($candidate);

        if ($portfolio->isEmpty()) {
            return false;
        }

        $query = Alert::query()->withoutGlobalScopes()->whereKey($alert->id);
        $portfolio->constrainAlerts($query);

        return $query->exists();
    }

    private function generateReferenceNumber(): string
    {
        $prefix = 'ALT-'.now()->format('Ym').'-';

        // lockForUpdate() cannot be combined with an aggregate count() query
        // on PostgreSQL ("FOR UPDATE is not allowed with aggregate
        // functions"), so the matching rows are locked and counted in PHP.
        $sequence = Alert::withoutGlobalScopes()
            ->where('reference_number', 'like', $prefix.'%')
            ->lockForUpdate()
            ->pluck('id')
            ->count() + 1;

        return $prefix.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);
    }
}
