<?php

// Ye Meta ka delivery update temporarily rakhta hai jab matching message abhi save nahi hua. Message milne par update apply hota hai.

namespace App\Models;
use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
class PendingMessageStatus extends Model {
    use BelongsToAccount;
    protected $fillable = ['owner_id','phone_number_id','wamid','status','error_code','error_title','error_details','status_at'];
    protected $casts = ['status_at'=>'datetime'];
}
