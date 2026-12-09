<?php

// Ye API se aayi enquiry ya message request ka log hai. Request details, message status aur errors API Reports mein dikhte hain.

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EnquiryApiLog extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'owner_id',
        'api_key_id', 'application_name', 'enquiry_id', 'enquiry_type', 'phone',
        'template_name', 'status', 'message_id', 'whatsapp_message_id', 'error_reason',
        'source', 'recipient_name', 'error_code', 'status_at', 'broadcast_recipient_id',
        'request_method', 'request_endpoint', 'http_status', 'duration_ms',
    ];

    protected $casts = [
        'status_at' => 'datetime',
        'http_status' => 'integer',
    ];

    public function apiKey(): BelongsTo
    {
        try {
            return $this->belongsTo(ApiKey::class);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function message(): BelongsTo
    {
        try {
            return $this->belongsTo(Message::class);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
