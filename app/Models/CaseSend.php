<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCase;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Kyle, 2026-12-10: a non-objection letter or vendor query the CMO chose to
 * send, now or in 24 hours. Waiting until it is sent, cancelled or failed
 * (one of the three, once). Written only by App\Workflow\Sends\CaseSends.
 * Staff only; vendors see what was sent, never this row. Never deleted.
 */
class CaseSend extends Model
{
    use BelongsToCase, HasUlids;

    public const LETTER = 'LETTER';

    public const QUERY = 'QUERY';

    /** A new file for a letter already issued: no status change. */
    public const REPLACEMENT = 'REPLACEMENT';

    /** Fixed failure codes => what the case page says. */
    public const FAILURES = [
        'letter_scan' => 'The letter did not pass its virus check, so it was not sent. Upload it again.',
        'not_allowed' => 'The person who sent it may no longer do so, so it was not sent.',
        'not_ready' => 'The priority or the hardcopy answer was missing, so it was not sent.',
        'query_open' => 'A query to the vendor is already open, so a second one was not sent.',
        'error' => 'It could not be sent. Try again.',
    ];

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('case_sends are never deleted'));
    }

    protected function casts(): array
    {
        return [
            'letter_date' => 'date',
            'due_at' => 'datetime',
            'sent_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    /** Not sent, cancelled or failed. */
    public function scopeWaiting(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('sent_at'))
            ->whereNull($this->qualifyColumn('cancelled_at'))
            ->whereNull($this->qualifyColumn('failed_at'));
    }

    public function isWaiting(): bool
    {
        return $this->sent_at === null && $this->cancelled_at === null && $this->failed_at === null;
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id')->withoutGlobalScopes();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
