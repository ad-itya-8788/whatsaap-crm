<?php

// Ye file template create aur edit inputs validate karna ke liye hai.

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTemplateRequest extends FormRequest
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
            $required = $this->isMethod('post') ? 'required' : 'sometimes';

            return [
                'name' => [$required, 'string', 'max:255', 'regex:/^[a-z0-9_]+$/', Rule::unique('message_templates', 'name')->ignore($this->route('message_template')?->id)],
                'category' => [$required, 'in:UTILITY,MARKETING,AUTHENTICATION'],
                'language' => [$required, 'string', 'max:20'],
                'body_text' => [$required, 'string', 'max:4096'],
                'header_data' => ['nullable', 'array'],
                'header_data.type' => ['nullable', 'in:TEXT,IMAGE,VIDEO,DOCUMENT'],
                'header_data.text' => ['nullable', 'required_if:header_data.type,TEXT', 'string', 'max:60'],
                'header_data.handle' => ['nullable', 'required_if:header_data.type,IMAGE,VIDEO,DOCUMENT', 'string', 'max:1024'],
                'footer_text' => ['nullable', 'string', 'max:2048'],
                'buttons' => ['nullable', 'array', 'max:3'],
                'buttons.*' => ['string', 'max:128'],
                'sample_values' => ['nullable', 'array'],
                'sample_values.*' => ['string', 'max:255'],
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
