<?php

// Ye file template recipient aur send inputs validate karna ke liye hai.

namespace App\Http\Requests;

use App\Support\AccountContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SendTemplateRequest extends FormRequest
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
                'contact_id' => ['required', 'integer', Rule::exists('contacts', 'id')->where('owner_id', AccountContext::currentOwnerId())],
                'variables' => ['nullable', 'array'],
                'variables.*' => ['string', 'max:1024'],
                'header_text' => ['nullable', 'string', 'max:1024'],
                'button_params' => ['nullable', 'array', 'max:10'],
                'button_params.*' => ['nullable', 'string', 'max:1024'],
                'header_file' => ['nullable', 'file'],
                'header_media_url' => ['nullable', 'url:https', 'max:2048'],
                'header_filename' => ['nullable', 'string', 'max:255'],
                'idempotency_key' => ['nullable', 'string', 'max:128'],
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
