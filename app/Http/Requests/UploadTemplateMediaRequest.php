<?php

// Ye file template media upload validate karna ke liye hai.

namespace App\Http\Requests;

use App\Support\WhatsappMedia;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class UploadTemplateMediaRequest extends FormRequest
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
                'type' => ['required', 'in:IMAGE,VIDEO,DOCUMENT'],
                'file' => [
                    'required',
                    'file',
                    function (string $attribute, mixed $value, \Closure $fail): void {
                        try {
                            if ($value instanceof UploadedFile && ($error = WhatsappMedia::uploadError($value, (string) $this->input('type')))) {
                                $fail($error);
                            }
                        } catch (\Throwable $unexpectedError) {
                            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                            throw $unexpectedError;
                        }
                    },
                ],
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
