<?php

// Ye file template preview upload validate karna ke liye hai.

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UploadTemplatePreviewRequest extends FormRequest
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
                'file' => ['required', 'image', 'mimes:jpg,jpeg,png', 'max:5120'],
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}

