<?php

// Ye file broadcast template, audience aur schedule validate karna ke liye hai.

namespace App\Http\Requests;

use App\Support\AccountContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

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
                'template_id' => ['required', Rule::exists('message_templates', 'id')->where('owner_id', AccountContext::currentOwnerId())],
                'scheduled_at' => ['nullable', 'date', 'after_or_equal:now'],
                'send_now' => ['nullable', 'boolean'],
                'audience' => ['required', 'array'],
                'audience.type' => ['required', 'in:all,tags,csv'],
                'audience.tag_ids' => ['nullable', 'array'],
                'audience.tag_ids.*' => [Rule::exists('tags', 'id')->where('owner_id', AccountContext::currentOwnerId())],
                'audience.exclude_tag_ids' => ['nullable', 'array'],
                'audience.exclude_tag_ids.*' => [Rule::exists('tags', 'id')->where('owner_id', AccountContext::currentOwnerId())],
                'audience.phones' => ['nullable', 'string'],
                'audience.csv_file' => ['nullable', 'file', 'mimes:txt,csv', 'max:10240'],
                'audience.opt_in_confirmed' => ['nullable', 'boolean'],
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
