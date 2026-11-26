<?php

namespace App\Http\Resources;

use App\Enums\AlertStatus;
use App\Models\Alert;
use App\Policies\AlertPolicy;
use App\Services\AlertService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * GET /alerts/{id}: full alert detail plus its feedback thread and version
 * history (FR-ALERT-006, API-001 AlertDetail schema), and allowed_actions
 * for the REQUESTING user from AlertPolicy, so the alert page and the HQ
 * workspace offer exactly what the API accepts. `delegation` (FR-ALERT-007:
 * the latest delegation and its note) is an internal HQ note: only the PS
 * or Acting PS and the people it was delegated to see it; everyone else,
 * the submitting attache and the oversight roles included, gets null.
 *
 * @mixin Alert
 */
class AlertDetailResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference_number' => $this->reference_number,
            'country' => $this->country,
            'sector' => $this->sector,
            'product_category' => $this->product_category,
            'product_description' => $this->product_description,
            'intelligence_type' => $this->intelligence_type,
            'intelligence_source' => $this->intelligence_source,
            'urgency' => $this->urgency,
            'confidence_rating' => $this->confidence_rating,
            'tags' => $this->tags,
            'status' => $this->status,
            'mission' => $this->whenLoaded('mission', fn () => [
                'id' => $this->mission->id,
                'name' => $this->mission->name,
            ]),
            'submitted_by' => $this->whenLoaded('submittedBy', fn () => [
                'id' => $this->submittedBy->id,
                'full_name' => $this->submittedBy->full_name,
            ]),
            'assigned_to' => $this->whenLoaded('assignedTo', fn () => $this->assignedTo ? [
                'id' => $this->assignedTo->id,
                'full_name' => $this->assignedTo->full_name,
            ] : null),
            'attachments' => $this->whenLoaded('attachments', fn () => $this->attachments->map(fn ($attachment) => [
                'id' => $attachment->id,
                'original_filename' => $attachment->original_filename,
                'file_size_bytes' => $attachment->file_size_bytes,
                'mime_type' => $attachment->mime_type,
                'created_at' => $attachment->created_at,
            ])),
            'feedback' => $this->whenLoaded('feedback', fn () => $this->feedback->map(fn ($entry) => [
                'id' => $entry->id,
                'content' => $entry->content,
                'posted_by' => $entry->relationLoaded('postedBy') && $entry->postedBy ? [
                    'id' => $entry->postedBy->id,
                    'full_name' => $entry->postedBy->full_name,
                ] : null,
                'created_at' => $entry->created_at,
            ])),
            // FR-ALERT-012: each version is the alert's content before an edit, and who made that edit.
            'versions' => $this->whenLoaded('versions', fn () => $this->versions->map(fn ($version) => [
                'id' => $version->id,
                'snapshot' => $version->content(),
                'edited_by_user_id' => $version->edited_by_user_id,
                'edited_by' => $version->relationLoaded('editedBy') && $version->editedBy ? [
                    'id' => $version->editedBy->id,
                    'full_name' => $version->editedBy->full_name,
                ] : null,
                'created_at' => $version->created_at,
            ])),
            'allowed_actions' => $this->allowedActions($request),
            'delegation' => $this->delegationFor($request),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function delegationFor(Request $request): ?array
    {
        $user = $request->user();
        $role = $user?->role?->name;
        $canDelegate = $user !== null && Gate::forUser($user)->allows('delegate', $this->resource);

        // Only someone who delegates, or could have been delegated to, can see it.
        if ($user === null || (! $canDelegate && ! in_array($role, AlertPolicy::DELEGATE_ROLES, true))) {
            return null;
        }

        $delegation = app(AlertService::class)->latestDelegation($this->resource);

        if ($delegation === null) {
            return null;
        }

        return $canDelegate || in_array($user->id, array_column($delegation['delegates'], 'id'), true) ? $delegation : null;
    }

    /**
     * @return array{edit: bool, delegate: bool, acknowledge: bool, post_feedback: bool}
     */
    private function allowedActions(Request $request): array
    {
        $user = $request->user();

        if ($user === null) {
            return ['edit' => false, 'delegate' => false, 'acknowledge' => false, 'post_feedback' => false];
        }

        $gate = Gate::forUser($user);

        return [
            'edit' => $gate->allows('update', $this->resource),
            'delegate' => $gate->allows('delegate', $this->resource),
            'acknowledge' => $this->status !== AlertStatus::Acknowledged && $gate->allows('acknowledge', $this->resource),
            'post_feedback' => $gate->allows('postFeedback', $this->resource),
        ];
    }
}
