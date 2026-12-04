<?php

// Ye workspace ka team invite record hai. Invite link ka token, role, expiry aur acceptance track karne ke kaam aata hai.

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AccountInvitation extends Model
{
    use BelongsToAccount;

    protected $guarded = ['id'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        try {
            return [
                'accepted_at' => 'datetime',
                'expires_at' => 'datetime',
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function scopePending(Builder $query): Builder
    {
        try {
            return $query->whereNull('accepted_at')->where('expires_at', '>', now());
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
