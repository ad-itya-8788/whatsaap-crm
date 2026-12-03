<?php

use App\Support\Phone;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('contacts')->select('id', 'name', 'phone', 'phone_normalized', 'wa_user_id')->chunkById(250, function ($contacts) {
            foreach ($contacts as $contact) {
                $phone = $contact->phone_normalized ?: $contact->phone ?: $contact->wa_user_id;

                if (Phone::isPlaceholderName($contact->name, $phone)) {
                    DB::table('contacts')->where('id', $contact->id)->where('name', $contact->name)->update(['name' => null]);
                }

                $normalized = $phone && Phone::hasNumberFormat($phone) ? Phone::normalize($phone) : null;
                if ($normalized && $normalized !== $contact->phone_normalized
                    && strlen($normalized) >= 8 && strlen($normalized) <= 15
                    && ! DB::table('contacts')->where('phone_normalized', $normalized)->exists()) {
                    DB::table('contacts')->where('id', $contact->id)
                        ->where('phone_normalized', $contact->phone_normalized)->update(['phone_normalized' => $normalized]);
                }
            }
        });
    }

    public function down(): void
    {
        // The fallback remains available from the phone without restoring it as a contact name.
    }
};
