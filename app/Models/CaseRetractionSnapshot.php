<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Kyle, 2026-12-08: the application as it stood when the vendor retracted it
 * (RetractionSnapshot::capture). Insert-only: never updated or deleted.
 */
class CaseRetractionSnapshot extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'summary' => 'array',
            'retraction_number' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Retraction snapshots are insert-only.'));
        static::deleting(fn () => throw new LogicException('Retraction snapshots are never deleted.'));
    }

    public function procurementCase(): BelongsTo
    {
        return $this->belongsTo(ProcurementCase::class, 'case_id')->withoutGlobalScopes();
    }
}
