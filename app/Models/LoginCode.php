<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Kyle, 2026-12-14: one emailed sign-in code (its sha256 only). Never deleted:
 * a used, replaced or locked code has used_at set.
 *
 * @property int $id
 * @property int $user_id
 * @property string $code_hash
 * @property Carbon $expires_at
 * @property int $attempts
 * @property Carbon|null $used_at
 */
class LoginCode extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'code_hash', 'expires_at'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }
}
