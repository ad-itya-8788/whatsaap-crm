<?php

// Ye file template variables se Meta send payload banana ke liye hai.

namespace App\Services;

use App\Models\MessageTemplate;
use RuntimeException;

class TemplateSendBuilder
{
    private const PLACEHOLDER = '/\{\{\s*([1-9][0-9]*|[a-zA-Z_][a-zA-Z0-9_]*)\s*\}\}/';

    public static function placeholders(?string $text): array
    {
        preg_match_all(self::PLACEHOLDER, (string) $text, $matches);
        $names = array_values(array_unique($matches[1]));
        if ($names && ctype_digit($names[0])) {
            sort($names, SORT_NUMERIC);
        }

        return $names;
    }

    public static function renderText(?string $text, array $values): string
    {
        $keys = array_flip(self::placeholders($text));
        $list = array_is_list($values);
        return preg_replace_callback(self::PLACEHOLDER, static function (array $match) use ($values, $keys, $list): string {
            $name = $match[1];
            $key = $list ? (ctype_digit($name) ? (int) $name - 1 : $keys[$name]) : $name;

            return (string) ($values[$key] ?? $match[0]);
        }, (string) $text);
    }

    public function components(MessageTemplate $template, array $params = [], ?array $headerMedia = null): array
    {
        return $this->buildComponents($template, $params, $headerMedia, includeMedia: true);
    }

    public function validateParameters(MessageTemplate $template, array $params): void
    {
        $this->buildComponents($template, $params, null, includeMedia: false);
    }

    private function buildComponents(MessageTemplate $template, array $params, ?array $headerMedia, bool $includeMedia): array
    {
        try {
            $components = [];
            $header = $includeMedia || ! $template->mediaHeaderType()
                ? $this->headerComponent($template, $params, $headerMedia)
                : null;
            if ($header) {
                $components[] = $header;
            }

            $body = $this->bodyComponent($template, $params);
            if ($body) {
                $components[] = $body;
            }

            foreach ((array) ($template->buttons ?? []) as $index => $button) {
                if (! is_array($button)) {
                    continue;
                }

                if (self::usesBodyAuthenticationCode($template, $button)) {
                    $code = $body['parameters'][0]['text'] ?? null;
                    if (! is_string($code) || trim($code) === '') {
                        throw new RuntimeException('Enter the authentication code before sending.');
                    }
                    $components[] = $this->button('url', (int) $index, [['type' => 'text', 'text' => $code]]);
                    continue;
                }

                $component = $this->buttonComponent($button, (int) $index, $params['button_params'][$index] ?? $params['button_params'][(string) $index] ?? null);
                if ($component) {
                    $components[] = $component;
                }
            }

            return $components;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public static function usesBodyAuthenticationCode(MessageTemplate $template, array $button): bool
    {
        return $template->category === 'AUTHENTICATION'
            && (($button['otp_type'] ?? null) === 'COPY_CODE'
                || str_starts_with((string) ($button['url'] ?? ''), 'https://www.whatsapp.com/otp/code/'));
    }

    private function headerComponent(MessageTemplate $template, array $params, ?array $headerMedia): ?array
    {
        try {
            $type = strtolower((string) ($template->header_type ?? ''));
            if ($type === '') {
                return null;
            }

            if ($type === 'text') {
                $names = self::placeholders($template->header_content);
                if ($names === []) {
                    return null;
                }

                $key = ctype_digit($names[0]) ? (int) $names[0] - 1 : $names[0];
                $values = $params['header_params'] ?? [$key => $params['header_text'] ?? null];

                return [
                    'type' => 'header',
                    'parameters' => $this->textParameters($names, $values, 'header'),
                ];
            }

            if (! $template->mediaHeaderType()) {
                return null;
            }

            $media = [];
            if ($headerMedia && ! empty($headerMedia['id'])) {
                $media['id'] = (string) $headerMedia['id'];
            } elseif ($headerMedia && ! empty($headerMedia['url'])) {
                $media['link'] = (string) $headerMedia['url'];
            } else {
                throw new RuntimeException('Add reusable header media in Templates before sending this template.');
            }

            if ($type === 'document' && $headerMedia && ! empty($headerMedia['filename'])) {
                $media['filename'] = (string) $headerMedia['filename'];
            }

            return [
                'type' => 'header',
                'parameters' => [[
                    'type' => $type,
                    $type => $media,
                ]],
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function bodyComponent(MessageTemplate $template, array $params): ?array
    {
        try {
            $names = self::placeholders($template->body_text);
            if (! $names && $template->category === 'AUTHENTICATION') {
                $names = ['1'];
            }
            if ($names === []) {
                return null;
            }

            return [
                'type' => 'body',
                'parameters' => $this->textParameters($names, (array) ($params['body'] ?? []), 'body'),
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function buttonComponent(array $button, int $index, mixed $override): ?array
    {
        try {
            $type = strtoupper((string) ($button['type'] ?? ''));
            $override = $override === null || $override === '' ? null : (string) $override;

            if ($type === 'URL') {
                if (! preg_match('/\{\{[^{}]+\}\}/', (string) ($button['url'] ?? ''))) {
                    return null;
                }

                if ($override === null) {
                    throw new RuntimeException("Enter a URL suffix for button ".($index + 1).'.');
                }

                return $this->button('url', $index, [['type' => 'text', 'text' => $override]]);
            }

            if ($type === 'COPY_CODE') {
                $example = $button['example'] ?? '';
                $code = $override ?? (string) (is_array($example) ? ($example[0] ?? '') : $example);
                if ($code === '') {
                    throw new RuntimeException("Enter a coupon code for button ".($index + 1).'.');
                }

                return $this->button('copy_code', $index, [['type' => 'coupon_code', 'coupon_code' => $code]]);
            }

            if ($type === 'QUICK_REPLY' && $override !== null) {
                return $this->button('quick_reply', $index, [['type' => 'payload', 'payload' => $override]]);
            }

            return null;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function button(string $subType, int $index, array $parameters): array
    {
        try {
            return [
                'type' => 'button',
                'sub_type' => $subType,
                'index' => (string) $index,
                'parameters' => $parameters,
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function textParameters(array $names, array $values, string $component): array
    {
        $list = array_is_list($values);
        return array_map(function (string $name, int $index) use ($values, $list, $component): array {
            $positional = ctype_digit($name);
            $key = $list ? ($positional ? (int) $name - 1 : $index) : $name;
            $value = (string) ($values[$key] ?? '');
            if (trim($value) === '') {
                throw new RuntimeException("Enter a value for the {$component} variable {$name}.");
            }

            return ['type' => 'text', 'text' => $value] + ($positional ? [] : ['parameter_name' => $name]);
        }, $names, array_keys($names));
    }
}
