<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One text CoachNear sent (or, in test mode, would have sent). */
class TextMessage extends Model
{
    public const LOGGED = 'logged';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    protected $fillable = [
        'user_id',
        'kind',
        'to',
        'body',
        'status',
        'provider_sid',
        'error',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** +19515550123 → (951) ***-0123, so the admin list doesn't show full numbers. */
    public function maskedTo(): string
    {
        $digits = substr(preg_replace('/\D/', '', $this->to), -10);

        return strlen($digits) === 10
            ? '('.substr($digits, 0, 3).') ***-'.substr($digits, 6)
            : '***';
    }
}
