<?php

// Ye AI knowledge base ka document hai. Iske content ko chunks mein baantkar AI ko jawab dene ke liye context milta hai.

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiKnowledgeDocument extends Model
{
    use BelongsToAccount;

    protected $fillable = ['owner_id', 'title', 'content', 'source', 'is_active'];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function chunks(): HasMany
    {
        try {
            return $this->hasMany(AiKnowledgeChunk::class, 'document_id');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
