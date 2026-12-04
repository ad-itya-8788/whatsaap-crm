<?php

// Ye contacts ko group ya filter karne ke liye lagaya gaya label hai.

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Tag extends Model
{
    use BelongsToAccount, HasFactory;

    protected $fillable = ['owner_id', 'name', 'color'];

    public function contacts(): BelongsToMany
    {
        try {
            return $this->belongsToMany(Contact::class, 'contact_tag');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
