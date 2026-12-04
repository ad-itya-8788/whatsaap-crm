<?php

// Ye file message reactions validate karna ke liye hai.

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReactMessageRequest extends FormRequest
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
                'emoji' => ['present', 'nullable', 'string', 'max:16'],
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
