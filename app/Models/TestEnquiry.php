<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;

class TestEnquiry extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'owner_id', 'api_key_id', 'enquiry_id', 'name', 'phone', 'email', 'enquiry_type',
        'branch', 'course', 'form_data', 'template_name', 'template_language', 'message_id',
        'status', 'error_message', 'consent_at',
    ];

    protected $hidden = ['form_data', 'api_key_id'];

    protected $casts = ['form_data' => 'array', 'consent_at' => 'datetime'];
}
