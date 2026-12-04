<?php

// Ye CRM contact ka record hai. Naam, phone, WhatsApp details, tags aur uski chats dhoondhne ke kaam aata hai.

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Contact extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'owner_id', 'user_id', 'phone', 'phone_normalized', 'wa_user_id', 'wa_username',
        'name', 'email', 'company', 'avatar_url',
    ];

    public function fillMissingName(?string $name): void
    {
        try {
            $phone = $this->phone_normalized ?: $this->phone ?: $this->wa_user_id;
            $name = self::providedName($name, $phone);

            if ($name === null) {
                return;
            }

            if (trim((string) $this->name) === '' || Phone::isPlaceholderName($this->name, $phone)) {
                // Guard against another request assigning a name since this contact was loaded.
                static::whereKey($this->id)->where('name', $this->name)->update(['name' => $name]);
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public static function providedName(?string $name, ?string $phone): ?string
    {
        try {
            $name = trim((string) $name);

            return $name === '' || Phone::isPlaceholderName($name, $phone) ? null : mb_substr($name, 0, 255);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function conversations(): HasMany
    {
        try {
            return $this->hasMany(Conversation::class);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function tags(): BelongsToMany
    {
        try {
            return $this->belongsToMany(Tag::class, 'contact_tag');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function notes(): HasMany
    {
        try {
            return $this->hasMany(ContactNote::class);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
