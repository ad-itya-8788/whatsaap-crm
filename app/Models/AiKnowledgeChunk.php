<?php

// Ye AI knowledge document ka chhota hissa hai. Iske text aur embedding se AI relevant information dhoondhta hai.

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiKnowledgeChunk extends Model
{
    use BelongsToAccount;

    protected $fillable = ['owner_id', 'document_id', 'chunk_index', 'content', 'embedding'];

    public function document(): BelongsTo
    {
        try {
            return $this->belongsTo(AiKnowledgeDocument::class, 'document_id');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
