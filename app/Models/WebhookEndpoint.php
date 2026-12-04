<?php

// Ye external URL ka record hai jahan CRM ke selected events bheje jaate hain. Delivery attempts ka status bhi track karta hai.

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;

class WebhookEndpoint extends Model
{
    use BelongsToAccount;

    public const EVENTS = ['message.received', 'message.status_updated', 'conversation.created'];

    protected $fillable = ['owner_id', 'created_by', 'url', 'secret', 'events', 'is_active'];

    protected $hidden = ['secret'];

    protected $casts = [
        'secret' => 'encrypted',
        'events' => 'array',
        'is_active' => 'boolean',
        'last_delivery_at' => 'datetime',
    ];
}
