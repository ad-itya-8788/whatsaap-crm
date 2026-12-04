<?php

// Ye shared trait owner_id ke through workspace data scope karta hai. Isse ek workspace ka data doosre workspace ki queries mein nahi aata.

namespace App\Models\Concerns;

use App\Models\User;
use App\Support\AccountContext;
use App\Support\BackendExceptionLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait BelongsToAccount
{
    public static function bootBelongsToAccount(): void
    {
        try {
            static::addGlobalScope('account', function (Builder $builder): void {
                try {
                    $ownerId = AccountContext::currentOwnerId();
                    if ($ownerId === null) {
                        $builder->whereRaw('1 = 0');

                        return;
                    }

                    $builder->where($builder->getModel()->qualifyColumn('owner_id'), $ownerId);
                } catch (\Throwable $unexpectedError) {
                    BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            });

            static::creating(function (Model $model): void {
                try {
                    $ownerId = AccountContext::currentOwnerId();
                    $explicitOwner = $model->getAttribute('owner_id');
                    abort_if($ownerId !== null && $explicitOwner !== null && (int) $explicitOwner !== $ownerId, 403);
                    abort_unless($ownerId !== null || $explicitOwner !== null, 403);
                    $model->setAttribute('owner_id', $ownerId ?? $explicitOwner);
                } catch (\Throwable $unexpectedError) {
                    BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            });
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function owner(): BelongsTo
    {
        try {
            return $this->belongsTo(User::class, 'owner_id');
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function scopeForOwner(Builder $query, int $ownerId): Builder
    {
        try {
            return $query->withoutGlobalScope('account')
                ->where($this->getTable().'.owner_id', $ownerId);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
