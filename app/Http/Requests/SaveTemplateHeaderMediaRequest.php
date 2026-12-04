<?php

// Ye file reusable template header media validate karna ke liye hai.

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SaveTemplateHeaderMediaRequest extends FormRequest
{
    public function rules(): array
    {
        try {
            return [
                'file' => ['nullable', 'required_without_all:url,remove', 'prohibits:url', 'file', 'max:102400'],
                'url' => ['nullable', 'required_without_all:file,remove', 'prohibits:file', 'url:https', 'max:2048'],
                'remove' => ['sometimes', 'accepted', 'prohibits:file,url'],
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
