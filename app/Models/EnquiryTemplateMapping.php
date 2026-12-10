<?php

// Ye enquiry type ko WhatsApp template se jodta hai. API request ki fields ko template variables mein bharne ke kaam aata hai.

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use App\Services\TemplateSendBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EnquiryTemplateMapping extends Model
{
    use BelongsToAccount;

    public const BASE_FIELDS = ['enquiry_id', 'enquiry_type', 'phone'];
    public const OPTIONAL_FIELDS = ['name', 'branch', 'course'];

    protected $fillable = [
        'owner_id',
        'api_key_id', 'message_template_id', 'whatsapp_config_id', 'enquiry_type',
        'template_name', 'template_language', 'variable_map', 'is_active',
    ];

    protected $casts = [
        'variable_map' => 'array',
        'is_active' => 'boolean',
    ];

    public static function requiredVariables(MessageTemplate $template): array
    {
        $variables = [];
        foreach (['body' => $template->body_text, 'header' => strtolower((string) $template->header_type) === 'text' ? $template->header_content : null] as $component => $text) {
            foreach (TemplateSendBuilder::placeholders($text) as $name) {
                $variables[] = ['key' => "$component.$name", 'component' => $component, 'name' => $name];
            }
        }

        foreach ($template->buttons ?? [] as $index => $button) {
            if (! is_array($button) || TemplateSendBuilder::usesBodyAuthenticationCode($template, $button)) {
                continue;
            }
            $type = strtoupper((string) ($button['type'] ?? ''));
            $name = match ($type) {
                'URL' => TemplateSendBuilder::placeholders($button['url'] ?? null)[0] ?? null,
                'COPY_CODE' => 'coupon_code',
                default => null,
            };
            if ($name !== null) {
                $variables[] = ['key' => "button.$index", 'component' => 'button', 'name' => $name, 'index' => (int) $index];
            }
        }

        return $variables;
    }

    public static function requestField(string $field): ?string
    {
        if (in_array($field, [...self::BASE_FIELDS, ...self::OPTIONAL_FIELDS], true)) {
            return $field;
        }
        if ($field === 'parent_name') {
            return 'name';
        }

        $name = str_starts_with($field, 'variables.') ? substr($field, 10) : $field;
        if (! preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $name)
            || preg_match('/\A(?:(?:header_)?media(?:_|\z)|header_(?:file|filename)\z|(?:image|video|document)_(?:url|id|file)\z)/i', $name)) {
            return null;
        }

        return 'variables.'.$name;
    }

    public function mappedFields(): array
    {
        $configured = $this->variable_map ?? [];
        if (! $this->template) {
            return $configured;
        }

        $fields = array_is_list($configured) ? [] : $configured;
        $bodyIndex = 0;
        foreach (self::requiredVariables($this->template) as $variable) {
            $key = $variable['key'];
            $name = $variable['name'];
            if ($variable['component'] === 'body' && array_is_list($configured)) {
                $fields[$key] = $configured[$bodyIndex++] ?? null;
            } elseif ($variable['component'] === 'header' && ctype_digit($name) && array_is_list($configured)) {
                $fields[$key] = 'variables.header_text';
            }
            if (! ctype_digit($name)) {
                $fields[$key] = ($fields[$key] ?? null) ?: self::requestField($name);
            }
        }

        return $fields;
    }

    public function apiFields(): array
    {
        $mapped = $this->mappedFields();
        $fields = [];
        foreach ($this->template ? self::requiredVariables($this->template) : [] as $variable) {
            $field = self::requestField((string) ($mapped[$variable['key']] ?? ''));
            if ($field && ! in_array($field, self::BASE_FIELDS, true)) {
                $fields[] = $field;
            }
        }

        return array_values(array_unique($fields));
    }

    public function missingRequirements(): array
    {
        $template = $this->template;
        $missing = [];
        if (! $template?->isApproved()) {
            $missing[] = 'Choose an approved template.';
        }
        if ($this->sender?->status !== 'connected') {
            $missing[] = 'Choose a connected WhatsApp sender.';
        }
        if (! $template) {
            return $missing;
        }
        if ($template->mediaHeaderType() && ! $template->hasStoredHeaderMedia()) {
            $missing[] = 'Upload a '.$template->mediaHeaderType().' file for the template header.';
        }
        if (! self::supportsHeader($template)) {
            $missing[] = 'Choose a template with a supported header format.';
        }
        $mapped = $this->mappedFields();
        foreach (self::requiredVariables($template) as $variable) {
            if (self::requestField((string) ($mapped[$variable['key']] ?? '')) === null) {
                $label = $variable['component'] === 'button'
                    ? 'button '.($variable['index'] + 1)
                    : $variable['component'].' {{'.$variable['name'].'}}';
                $missing[] = 'Map '.$label.' to a request field.';
            }
        }

        return $missing;
    }

    public static function supportsHeader(MessageTemplate $template): bool
    {
        return $template->mediaHeaderType() !== null || in_array(strtoupper((string) $template->header_type), ['', 'NONE', 'TEXT'], true);
    }

    public function loadEffectiveTemplate(): void
    {
        $template = $this->template;
        if ($template && $this->template_language && $this->template_language !== $template->language) {
            $variant = MessageTemplate::query()->where('name', $template->name)->where('language', $this->template_language)->first();
            if ($variant) {
                $this->setRelation('template', $variant);
            }
        }
    }

    public function apiKey(): BelongsTo
    {
        try {
            return $this->belongsTo(ApiKey::class);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function template(): BelongsTo
    {
        try {
            return $this->belongsTo(MessageTemplate::class, 'message_template_id');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function sender(): BelongsTo
    {
        try {
            return $this->belongsTo(WhatsappConfig::class, 'whatsapp_config_id');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
