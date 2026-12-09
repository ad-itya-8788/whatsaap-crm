<?php

namespace App\Services;

use App\Models\MessageTemplate;
use Illuminate\Validation\ValidationException;

final class TemplateApprovalPayload
{
    // WhatsApp template locales, not the application's UI locales.
    public const LANGUAGES = 'af sq ar az bn bg ca zh_CN zh_HK zh_TW hr cs da nl en en_GB en_US et fil fi fr de el gu ha he hi hu id ga it ja kn kk ko ky lo lv lt mk ms ml mr nb fa pl pt_BR pt_PT pa ro ru sr sk sl es es_AR es_MX es_ES sw sv ta te th tr uk ur uz vi zu';

    public static function languages(): array
    {
        return explode(' ', self::LANGUAGES);
    }

    public function build(MessageTemplate $template, bool $forSubmission = true): array
    {
        $this->require(preg_match('/\A[a-z0-9_]{1,255}\z/', $template->name) === 1, 'name', 'Use lowercase letters, digits and underscores.');
        $this->require(in_array($template->language, self::languages(), true), 'language', 'Select a supported WhatsApp template language.');
        $this->require(in_array($template->category, ['UTILITY', 'MARKETING', 'AUTHENTICATION'], true), 'category', 'Select a supported template category.');
        $samples = $template->sample_values ?? [];
        $this->require(empty($samples['_unsupported']), 'components', 'This template contains Meta components the editor cannot recreate.');
        $payload = $template->only(['name', 'category', 'language']);

        if ($template->category === 'AUTHENTICATION') {
            return $payload + ['components' => $this->authentication($template, $samples['_authentication'] ?? [])];
        }

        $body = (string) $template->body_text;
        $headerType = strtoupper((string) $template->header_type);
        $footer = (string) $template->footer_text;
        $buttons = $this->buttons($template->buttons ?? [], $template->category);
        $hasHeader = $headerType !== '' && $headerType !== 'NONE';
        $this->text($body, $hasHeader || $footer !== '' || $buttons ? 1024 : 4096, 'body_text', true);
        $bodyNames = $this->variables($body, 'body_text');
        if ($bodyNames) {
            $this->require(! preg_match('/^\s*\{\{|\}\}[\p{P}\s]*$/u', $body),
                'body_text', 'Add fixed text before the first variable and after the last variable.');
        }
        $headerNames = $headerType === 'TEXT' ? $this->variables((string) $template->header_content, 'header_data.text') : [];
        $this->require(count($headerNames) <= 1, 'header_data.text', 'A text header supports one variable.');
        $formats = array_unique(array_map(fn ($name) => ctype_digit($name) ? 'POSITIONAL' : 'NAMED', [...$bodyNames, ...$headerNames]));
        $this->require(count($formats) <= 1, 'body_text', 'Use either positional or named variables in both the body and header.');
        $format = $formats[0] ?? null;
        $components = [];
        if ($hasHeader) {
            $this->require(in_array($headerType, ['TEXT', 'IMAGE', 'VIDEO', 'DOCUMENT'], true), 'header_data.type', 'This header type is unsupported.');
            $header = ['type' => 'HEADER', 'format' => $headerType];
            if ($headerType === 'TEXT') {
                $header['text'] = (string) $template->header_content;
                $this->text($header['text'], 60, 'header_data.text');
                $header += $this->examples('header', $headerNames, $samples['_header'] ?? [], $format, $forSubmission);
            } else {
                $handle = (string) $template->header_handle;
                if ($forSubmission || $handle !== '') {
                    $this->require(self::approvalHandle($handle), 'header_data.handle', 'Upload a fresh approval sample for this media header.');
                    $header['example'] = ['header_handle' => [$handle]];
                }
            }
            $components[] = $header;
        }
        $components[] = ['type' => 'BODY', 'text' => $body] + $this->examples('body', $bodyNames, $samples, $format, $forSubmission);
        if ($footer !== '') {
            $this->text($footer, 60, 'footer_text');
            $this->require(! $this->variables($footer, 'footer_text'), 'footer_text', 'Footers cannot contain variables.');
            $components[] = ['type' => 'FOOTER', 'text' => $footer];
        }
        if ($buttons) {
            $components[] = ['type' => 'BUTTONS', 'buttons' => $buttons];
        }

        return $payload + ($format ? ['parameter_format' => $format] : []) + ['components' => $components];
    }

    public static function approvalHandle(string $handle): bool
    {
        // Resumable upload returns an opaque handle such as 4::…:e:…:s:… .
        return strlen($handle) <= 4096 && preg_match('/\A[0-9]+::\S{8,}\z/', $handle) === 1;
    }

    private function authentication(MessageTemplate $template, array $options): array
    {
        $this->require((bool) $options, 'authentication', 'Choose the authentication Copy Code settings before submitting.');
        $this->require(empty($template->sample_values['_custom_auth_body']), 'body_text', 'Meta generates the authentication body. Remove the custom body text.');
        $this->require(! $template->header_type && ! $template->footer_text, 'authentication', 'Meta generates authentication text. Remove the custom header and footer.');
        $button = $template->buttons[0] ?? [];
        $this->require(count($template->buttons ?? []) === 1 && ($button['type'] ?? null) === 'OTP'
            && ($button['otp_type'] ?? null) === 'COPY_CODE', 'buttons', 'The editor supports authentication with one OTP Copy Code button.');
        $this->text((string) ($button['text'] ?? ''), 25, 'buttons.0.text');
        $components = [['type' => 'BODY', 'add_security_recommendation' => (bool) ($options['add_security_recommendation'] ?? false)]];
        if (isset($options['code_expiration_minutes'])) {
            $minutes = filter_var($options['code_expiration_minutes'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 90]]);
            $this->require($minutes !== false, 'authentication.code_expiration_minutes', 'Enter an expiry from 1 to 90 minutes.');
            $components[] = ['type' => 'FOOTER', 'code_expiration_minutes' => $minutes];
        }
        $components[] = ['type' => 'BUTTONS', 'buttons' => [array_intersect_key($button, array_flip(['type', 'otp_type', 'text']))]];

        return $components;
    }

    private function variables(string $text, string $field): array
    {
        $remaining = preg_replace('/(?<!\{)\{\{(?:[1-9][0-9]*|[a-z][a-z0-9_]*)\}\}(?!\})/', '', $text);
        $this->require(! str_contains($remaining, '{{') && ! str_contains($remaining, '}}')
            && ! preg_match('/\{\s+\{|\}\s+\}/', $remaining), $field, 'Use placeholders such as {{1}} or {{student_name}}, without spaces.');
        $names = TemplateSendBuilder::placeholders($text);
        if ($names && ctype_digit($names[0])) {
            $this->require($names === array_map('strval', range(1, count($names))), $field, 'Number positional variables consecutively from {{1}}. Do not mix variable formats.');
        } elseif ($names) {
            $this->require(! array_filter($names, 'ctype_digit'), $field, 'Do not mix named and positional variables.');
        }

        return $names;
    }

    private function examples(string $component, array $names, array $samples, ?string $format, bool $forSubmission): array
    {
        if (! $names) {
            return [];
        }
        if ($component === 'body' && $format === 'POSITIONAL' && array_is_list($samples) && is_array($samples[0] ?? null)) {
            $samples = $samples[0];
        }
        $examples = [];
        foreach ($names as $index => $name) {
            $value = $samples[array_is_list($samples) ? $index : $name] ?? null;
            if (! $forSubmission && ($value === null || $value === '')) {
                return [];
            }
            $this->require(is_string($value) && trim($value) !== '' && mb_strlen($value) <= 255,
                $component === 'header' ? 'header_data.samples.'.$name : 'sample_values.'.$name, "Enter a sample value for the {$component} variable {{$name}}.");
            $examples[] = $format === 'NAMED' ? ['param_name' => $name, 'example' => $value] : $value;
        }
        $key = $component.'_text';

        return ['example' => $format === 'NAMED'
            ? [$key.'_named_params' => $examples]
            : [$key => $component === 'body' ? [$examples] : $examples]];
    }

    private function buttons(array $buttons, string $category): array
    {
        $this->require(count($buttons) <= 10, 'buttons', 'Use at most 10 buttons.');
        $result = [];
        $counts = [];
        $groups = [];
        foreach (array_values($buttons) as $index => $button) {
            $field = "buttons.{$index}";
            $button = is_string($button) ? ['type' => 'QUICK_REPLY', 'text' => $button] : $button;
            $this->require(is_array($button), $field, 'Enter a valid button.');
            $type = strtoupper((string) ($button['type'] ?? ''));
            $this->require(in_array($type, ['QUICK_REPLY', 'URL', 'PHONE_NUMBER', 'COPY_CODE'], true), $field.'.type', 'This button type cannot be submitted by the editor.');
            $counts[$type] = ($counts[$type] ?? 0) + 1;
            $group = $type === 'QUICK_REPLY' ? 'reply' : 'action';
            if (end($groups) !== $group) {
                $groups[] = $group;
            }
            $payload = ['type' => $type];
            if ($type !== 'COPY_CODE') {
                $payload['text'] = (string) ($button['text'] ?? '');
                $this->text($payload['text'], 25, $field.'.text');
                $this->require(! $this->variables($payload['text'], $field.'.text'), $field.'.text', 'Button labels cannot contain variables.');
            }
            if ($type === 'URL') {
                $url = (string) ($button['url'] ?? '');
                $dynamic = str_contains($url, '{{') || str_contains($url, '}}');
                $base = $dynamic ? substr($url, 0, -5) : $url;
                $this->require((! $dynamic || (str_ends_with($url, '{{1}}') && ! str_contains($base, '{') && ! str_contains($base, '}')))
                    && self::httpUrl($base) && mb_strlen($url) <= 2000, $field.'.url', 'Use an HTTP or HTTPS URL with an optional {{1}} suffix.');
                $payload['url'] = $url;
                if ($dynamic) {
                    $example = is_array($button['example'] ?? null) ? ($button['example'][0] ?? '') : ($button['example'] ?? '');
                    $this->require(is_string($example) && self::httpUrl($example) && str_starts_with($example, $base)
                        && strlen($example) > strlen($base) && strlen($example) <= 2000, $field.'.example', 'Provide a complete example URL with a sample suffix.');
                    $payload['example'] = [$example];
                }
            } elseif ($type === 'PHONE_NUMBER') {
                $payload['phone_number'] = (string) ($button['phone_number'] ?? '');
                $this->require(preg_match('/\A\+[1-9][0-9]{6,14}\z/', $payload['phone_number']) === 1, $field.'.phone_number', 'Use an international phone number beginning with +.');
            } elseif ($type === 'COPY_CODE') {
                $code = is_array($button['example'] ?? null) ? ($button['example'][0] ?? '') : ($button['example'] ?? '');
                $this->require($category === 'MARKETING', $field, 'Coupon copy-code buttons require a marketing template.');
                $this->require(is_string($code) && trim($code) !== '' && mb_strlen($code) <= 15, $field.'.example', 'Enter a coupon example of up to 15 characters.');
                $payload['example'] = [$code];
            }
            $result[] = $payload;
        }
        $this->require(($counts['URL'] ?? 0) <= 2 && ($counts['PHONE_NUMBER'] ?? 0) <= 1 && ($counts['COPY_CODE'] ?? 0) <= 1,
            'buttons', 'Use up to two URL buttons, one phone button and one copy-code button.');
        $this->require(count($groups) <= 2, 'buttons', 'Keep quick-reply buttons together in one group.');

        return $result;
    }

    private static function httpUrl(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_URL) !== false && in_array(parse_url($value, PHP_URL_SCHEME), ['http', 'https'], true);
    }

    private function text(string $text, int $limit, string $field, bool $multiline = false): void
    {
        $this->require(trim($text) !== '' && mb_strlen($text) <= $limit
            && ! preg_match($multiline ? '/[\x00-\x09\x0B-\x0C\x0E-\x1F]/' : '/[\x00-\x1F]/', $text)
            && ! str_contains($text, '     '), $field, "Enter text of up to {$limit} characters without unsupported whitespace.");
    }

    private function require(bool $condition, string $field, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
