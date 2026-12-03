<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreBroadcastRequest extends FormRequest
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
                'name' => ['required', 'string', 'max:120'],
                'template_id' => ['required', 'exists:message_templates,id'],
                'scheduled_at' => ['nullable', 'date', 'after_or_equal:now'],
                'send_now' => ['nullable', 'boolean'],
                'audience' => ['required', 'array'],
                'audience.type' => ['required', 'in:all,tags,csv'],
                'audience.tag_ids' => ['nullable', 'array'],
                'audience.tag_ids.*' => ['exists:tags,id'],
                'audience.exclude_tag_ids' => ['nullable', 'array'],
                'audience.exclude_tag_ids.*' => ['exists:tags,id'],
                'audience.phones' => ['nullable', 'string'],
                'audience.csv_file' => ['nullable', 'file', 'mimes:txt,csv', 'max:2048'],
                'personalization' => ['bail', 'nullable', 'array', function (string $attribute, array $value, \Closure $fail): void {
                    try {
                        $fields = validator($value, [
                            'header_text' => ['nullable', 'string', 'max:1024'],
                            'button_params' => ['nullable', 'array', 'max:10'],
                            'button_params.*' => ['nullable', 'string', 'max:1024'],
                        ]);
                        if ($fields->fails()) {
                            $fail($fields->errors()->first());
                        }
                    } catch (\Throwable $unexpectedError) {
                        \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                        throw $unexpectedError;
                    }
                }],
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
