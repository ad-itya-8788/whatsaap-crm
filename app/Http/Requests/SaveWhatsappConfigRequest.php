<?php

// Ye file WhatsApp connection form validate karna ke liye hai.

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SaveWhatsappConfigRequest extends FormRequest
{
    public function authorize(): bool
    {
        try {
            return true;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function rules(): array
    {
        try {
            return [
                'phone_number_id' => ['required', 'string', 'max:25', 'regex:/\A[0-9]+\z/'],
                'waba_id' => ['nullable', 'string', 'max:25', 'regex:/\A[0-9]+\z/'],
                'pin' => ['nullable', 'string', 'regex:/\A[0-9]{6}\z/'],
                'access_token' => ['nullable', 'string', 'max:4096'],
                'verify_token' => ['nullable', 'string', 'max:255'],
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
