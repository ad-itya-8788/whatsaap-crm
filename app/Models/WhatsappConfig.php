<?php

// Ye workspace ke WhatsApp connection ka record hai. Phone Number ID aur credentials se Meta API requests sahi connection par jaati hain.

namespace App\Models;
use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
class WhatsappConfig extends Model {
    use BelongsToAccount;
    protected $fillable = [
        'owner_id','phone_number_id','waba_id','access_token','verify_token','status','connected_at',
        'registered_at','subscribed_apps_at','last_registration_error','mirror_inbound_media'
    ];
    protected $casts = [
        'access_token'=>'encrypted','verify_token'=>'encrypted',
        'connected_at'=>'datetime','registered_at'=>'datetime','subscribed_apps_at'=>'datetime',
        'mirror_inbound_media'=>'boolean'
    ];
    public function accountInformationCacheKey(): string
    {
        return 'meta.whatsapp_account_information.'
            .hash('sha256', $this->owner_id.'|'.$this->getKey().'|'.$this->phone_number_id);
    }

    protected $hidden = ['access_token','verify_token'];
}
