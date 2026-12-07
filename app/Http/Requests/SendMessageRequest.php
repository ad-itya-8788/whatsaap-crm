<?php

// Ye file outgoing message aur attachments validate karna ke liye hai.

namespace App\Http\Requests;

use App\Support\AccountContext;
use App\Support\InteractiveMessage;
use App\Support\WhatsappMedia;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SendMessageRequest extends FormRequest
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
                'content_type' => ['required', 'in:text,image,video,audio,document,interactive,template'],
                'content_text' => [
                    'required_if:content_type,text,interactive',
                    'nullable',
                    'string',
                    'max:4096',
                    function (string $attribute, mixed $value, \Closure $fail): void {
                        try {
                            $type = (string) $this->input('content_type');
                            if ($type === 'audio' && filled($value)) {
                                $fail('WhatsApp audio does not support captions. Send the text separately.');
                            } elseif (! in_array($type, ['text', 'image', 'video', 'audio', 'document'], true) && is_string($value) && mb_strlen($value) > 1024) {
                                $fail('Interactive message text cannot exceed 1024 characters.');
                            } elseif (! in_array($type, ['text', 'interactive'], true) && is_string($value) && mb_strlen($value) > 1024) {
                                $fail('Attachment captions cannot exceed 1024 characters.');
                            }
                        } catch (\Throwable $unexpectedError) {
                            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                            throw $unexpectedError;
                        }
                    },
                ],
                'file' => [
                    'required_if:content_type,image,video,audio,document',
                    'prohibited_if:content_type,text,interactive,template',
                    'nullable',
                    'file',
                    function (string $attribute, mixed $value, \Closure $fail): void {
                        try {
                            if ($value instanceof UploadedFile && ($error = WhatsappMedia::uploadError($value, (string) $this->input('content_type')))) {
                                $fail($error);
                            }
                        } catch (\Throwable $unexpectedError) {
                            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                            throw $unexpectedError;
                        }
                    },
                ],
                'interactive_payload' => ['required_if:content_type,interactive', 'prohibited_unless:content_type,interactive', 'array', 'max:64'],
                'template_name' => ['required_if:content_type,template', 'prohibited_unless:content_type,template', 'string', 'max:512', Rule::exists('message_templates', 'name')->where('owner_id', AccountContext::currentOwnerId())],
                'template_language' => ['nullable', 'string', 'max:16'],
                'template_params' => ['nullable', 'array', 'max:20'],
                'template_params.*' => ['nullable', 'string', 'max:1024'],
                'header_text' => ['nullable', 'string', 'max:1024'],
                'button_params' => ['nullable', 'array', 'max:10'],
                'button_params.*' => ['nullable', 'string', 'max:1024'],
                'header_file' => ['prohibited_unless:content_type,template', 'nullable', 'file'],
                'header_media_url' => ['prohibited_unless:content_type,template', 'nullable', 'url:https', 'max:2048'],
                'header_filename' => ['nullable', 'string', 'max:255'],
                'reply_to_message_id' => ['nullable', 'integer', Rule::exists('messages', 'id')->where('owner_id', AccountContext::currentOwnerId())],
                'idempotency_key' => ['nullable', 'string', 'max:128'],
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function withValidator(Validator $validator): void
    {
        try {
            $validator->after(function (Validator $validator): void {
                try {
                    if ($this->input('content_type') === 'interactive') {
                        $this->validateInteractive($validator);
                    }
                } catch (\Throwable $unexpectedError) {
                    \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            });
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function validateInteractive(Validator $validator): void
    {
        try {
            $payload = $this->input('interactive_payload');
            if (is_array($payload)) {
                $payload['body'] ??= $this->input('content_text');
            }

            $interactive = InteractiveMessage::validate($payload);
            foreach ($interactive->errors()->messages() as $field => $messages) {
                foreach ($messages as $message) {
                    $validator->errors()->add($field, $message);
                }
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
