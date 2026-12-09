<?php

namespace App\Http\Requests;

use App\Models\MessageTemplate;
use App\Services\TemplateApprovalPayload;
use App\Services\TemplateSendBuilder;
use App\Support\AccountContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class StoreTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $template = $this->route('message_template');
        $required = $this->isMethod('post') ? 'required' : 'sometimes';
        $language = $this->input('language', $template?->language);
        $name = Rule::unique('message_templates', 'name')
            ->where('owner_id', AccountContext::currentOwnerId())->where('language', is_string($language) ? $language : '');
        if ($template) {
            $name->ignore($template->id);
        }
        $authentication = $this->input('category', $template?->category) === 'AUTHENTICATION';

        return [
            'name' => [$required, 'string', 'max:255', 'regex:/\A[a-z0-9_]+\z/', $name],
            'category' => [$required, 'in:UTILITY,MARKETING,AUTHENTICATION'],
            'language' => [$required, 'string', Rule::in(TemplateApprovalPayload::languages())],
            'body_text' => [$authentication ? 'nullable' : $required, 'string', 'max:4096'],
            'header_data' => ['nullable', 'array:type,text,handle,samples'],
            'header_data.type' => ['nullable', 'in:TEXT,IMAGE,VIDEO,DOCUMENT'],
            'header_data.text' => ['nullable', 'required_if:header_data.type,TEXT', 'string', 'max:60'],
            'header_data.handle' => ['nullable', 'required_if:header_data.type,IMAGE,VIDEO,DOCUMENT', 'string', 'max:4096'],
            'header_data.samples' => ['nullable', 'array', 'max:1'],
            'header_data.samples.*' => ['string', 'max:255'],
            'footer_text' => ['nullable', 'string', 'max:60'],
            'buttons' => ['nullable', 'array', 'max:10'],
            'buttons.*' => [function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) || is_array($value) && ! array_is_list($value)) {
                    return;
                }
                $fail('Enter a button label or a structured button.');
            }],
            'buttons.*.type' => ['sometimes', 'string', 'in:QUICK_REPLY,URL,PHONE_NUMBER,COPY_CODE,OTP'],
            'buttons.*.text' => ['sometimes', 'nullable', 'string', 'max:25'],
            'buttons.*.url' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'buttons.*.phone_number' => ['sometimes', 'nullable', 'string', 'max:16'],
            'buttons.*.example' => ['sometimes', 'nullable', function ($attribute, $value, $fail): void {
                if (is_string($value) && mb_strlen($value) <= 2000) {
                    return;
                }
                if (is_array($value) && array_is_list($value) && count($value) === 1
                    && is_string($value[0]) && mb_strlen($value[0]) <= 2000) {
                    return;
                }
                $fail('Enter one button example.');
            }],
            'buttons.*.otp_type' => ['sometimes', 'nullable', 'in:COPY_CODE'],
            'sample_values' => ['nullable', 'array', 'max:100'],
            'sample_values.*' => ['string', 'max:255'],
            'authentication' => ['nullable', 'array:add_security_recommendation,code_expiration_minutes'],
            'authentication.add_security_recommendation' => ['sometimes', 'boolean'],
            'authentication.code_expiration_minutes' => ['nullable', 'integer', 'between:1,90'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $existing = $this->route('message_template');
            $data = $validator->validated();
            if ($existing && ! array_key_exists('name', $data) && array_key_exists('language', $data)
                && MessageTemplate::query()->where('owner_id', AccountContext::currentOwnerId())
                    ->where('name', $existing->name)->where('language', $data['language'])->whereKeyNot($existing->id)->exists()) {
                $validator->errors()->add('language', 'This workspace already has this template name in that language.');
                return;
            }
            $template = $existing ? clone $existing : new MessageTemplate;
            $template->fill($this->attributesForTemplate($data));
            try {
                app(TemplateApprovalPayload::class)->build($template);
            } catch (ValidationException $failure) {
                foreach ($failure->errors() as $field => $messages) {
                    foreach ($messages as $message) {
                        $validator->errors()->add($field, $message);
                    }
                }
            }
        });
    }

    public function attributesForTemplate(array $data): array
    {
        $existing = $this->route('message_template');
        $samples = $data['sample_values'] ?? $existing?->sample_values ?? [];
        if (array_key_exists('sample_values', $data)) {
            $samples = $data['sample_values'] ?? [];
        }
        $prior = $existing?->sample_values ?? [];
        if (array_is_list($samples) && $samples) {
            $ordered = TemplateSendBuilder::placeholders($data['body_text'] ?? $existing?->body_text);
            $samples = array_intersect_key($samples, $ordered);
            $samples = array_combine(array_slice($ordered, 0, count($samples)), array_values($samples));
        }
        foreach (['_header', '_authentication', '_unsupported'] as $reserved) {
            unset($samples[$reserved]);
            if (array_key_exists($reserved, $prior)) {
                $samples[$reserved] = $prior[$reserved];
            }
        }
        if (array_key_exists('header_data', $data)) {
            $header = $data['header_data'] ?? [];
            $data['header_type'] = $header['type'] ?? null;
            $data['header_content'] = $header['text'] ?? null;
            $data['header_handle'] = $header['handle'] ?? null;
            unset($samples['_header']);
            if (isset($header['samples'])) {
                $samples['_header'] = $header['samples'];
            }
        }
        if (isset($data['authentication'])) {
            $samples['_authentication'] = $data['authentication'];
        }
        if (($data['category'] ?? $existing?->category) === 'AUTHENTICATION') {
            if (array_key_exists('body_text', $data) && filled($data['body_text'])) {
                $samples['_custom_auth_body'] = true;
            }
            $data['body_text'] = 'Your verification code is {{1}}.';
        } else {
            unset($samples['_authentication']);
        }
        $data['sample_values'] = $samples;
        if (isset($data['buttons'])) {
            $data['buttons'] = array_values(array_map(fn ($button) => is_string($button)
                ? ['type' => 'QUICK_REPLY', 'text' => $button]
                : array_intersect_key($button, array_flip(['type', 'text', 'url', 'phone_number', 'example', 'otp_type'])), $data['buttons']));
        }
        unset($data['header_data'], $data['authentication']);

        return $data;
    }
}
