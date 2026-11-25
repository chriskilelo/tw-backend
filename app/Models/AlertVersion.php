<?php

namespace App\Models;

use App\Models\Concerns\HasMinistryScope;
use App\Models\Concerns\IsAppendOnly;
use Database\Factories\AlertVersionFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlertVersion extends Model
{
    /** @use HasFactory<AlertVersionFactory> */
    use HasFactory, HasMinistryScope, HasUuids, IsAppendOnly;

    const UPDATED_AT = null;

    /**
     * The alert fields an attache can edit (FR-ALERT-011), and so the content a version
     * shows (FR-ALERT-012). The stored snapshot is the whole row; only these leave the API.
     *
     * @var list<string>
     */
    public const CONTENT_FIELDS = [
        'country', 'sector', 'product_category', 'product_description',
        'intelligence_type', 'intelligence_source', 'urgency',
        'confidence_rating', 'tags',
    ];

    protected $fillable = [
        'alert_id',
        'snapshot',
        'edited_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'snapshot' => 'array',
        ];
    }

    public function ministryScopeColumn(): ?string
    {
        return null;
    }

    public function ministryScopeRelation(): ?string
    {
        return 'alert';
    }

    public function alert(): BelongsTo
    {
        return $this->belongsTo(Alert::class);
    }

    /** Deactivated accounts are soft-deleted, but history keeps its authorship (BR-002). */
    public function editedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by_user_id')->withTrashed();
    }

    /**
     * The snapshot's content fields. Snapshots hold raw attributes, so tags arrive as
     * a JSON string and are decoded here.
     *
     * @return array<string, mixed>
     */
    public function content(): array
    {
        $snapshot = $this->snapshot ?? [];
        $content = [];
        foreach (self::CONTENT_FIELDS as $field) {
            $content[$field] = $snapshot[$field] ?? null;
        }
        if (is_string($content['tags'])) {
            $content['tags'] = json_decode($content['tags'], true);
        }

        return $content;
    }
}
