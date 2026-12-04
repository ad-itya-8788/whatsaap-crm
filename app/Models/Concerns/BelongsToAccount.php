<?php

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
                    if ($ownerId !== null) {
                        $builder->where($builder->getModel()->getTable().'.owner_id', $ownerId);
                    }
                } catch (\Throwable $unexpectedError) {
                    BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            });

            static::creating(function (Model $model): void {
                try {
                    if ($model->getAttribute('owner_id') === null) {
                        $ownerId = AccountContext::currentOwnerId();
                        if ($ownerId !== null) {
                            $model->setAttribute('owner_id', $ownerId);
                        }
                    }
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
