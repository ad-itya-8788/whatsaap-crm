<?php

// Ye file Meta template status updates sync karna ke liye hai.

namespace App\Services;

use App\Exceptions\MetaApiException;
use App\Models\MessageTemplate;
use App\Models\WhatsappConfig;
use RuntimeException;

class TemplateLifecycleService
{
    public const WEBHOOK_FIELDS = [
        'message_template_status_update',
        'message_template_quality_update',
        'message_template_components_update',
    ];

    public function __construct(private MetaCloudApiService $meta) {}

    public static function status(string $status): ?string
    {
        try {
            $status = strtoupper($status);

            return match ($status) {
                'PENDING_REVIEW' => 'PENDING',
                'REINSTATED' => 'APPROVED',
                'DELETED' => 'PENDING_DELETION',
                'DRAFT', 'PENDING', 'IN_REVIEW', 'APPROVED', 'REJECTED', 'PAUSED', 'DISABLED', 'IN_APPEAL', 'PENDING_DELETION', 'LIMIT_EXCEEDED', 'ARCHIVED' => $status,
                default => null,
            };
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public static function quality(mixed $value): ?string
    {
        try {
            $score = is_array($value) ? ($value['score'] ?? null) : $value;
            $score = is_string($score) ? strtoupper($score) : null;

            return in_array($score, ['GREEN', 'YELLOW', 'RED'], true) ? $score : null;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function syncRemoteItem(WhatsappConfig $config, array $item): ?MessageTemplate
    {
        try {
            $attributes = $this->remoteAttributes($config, $item);
            if ($attributes === null) {
                return null;
            }

            return MessageTemplate::updateOrCreate(
                array_intersect_key($attributes, array_flip(['owner_id', 'name', 'language'])),
                $attributes,
            );
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function syncRemoteItems(WhatsappConfig $config, array $items): int
    {
        $normalized = [];
        foreach ($items as $item) {
            $attributes = $this->remoteAttributes($config, $item);
            if ($attributes !== null) {
                $key = $attributes['name']."\0".$attributes['language'];
                $normalized[$key] = (new MessageTemplate($attributes))->getAttributes();
            }
        }

        foreach (array_chunk($normalized, 100, preserve_keys: true) as $batch) {
            $columns = array_keys(reset($batch));
            $comparisonColumns = array_values(array_diff($columns, ['owner_id', 'name', 'language', 'last_synced_at']));
            $current = MessageTemplate::forOwner($config->owner_id)
                ->whereIn('name', array_unique(array_column($batch, 'name')))
                ->whereIn('language', array_unique(array_column($batch, 'language')))
                ->get(['name', 'language', ...$comparisonColumns])
                ->keyBy(fn (MessageTemplate $template) => $template->name."\0".$template->language);
            $changed = array_filter($batch, function (array $row, string $key) use ($current, $comparisonColumns): bool {
                $existing = $current->get($key);
                if (! $existing) {
                    return true;
                }

                foreach ($comparisonColumns as $column) {
                    $value = $existing->getRawOriginal($column);
                    $incoming = $row[$column];
                    if (in_array($column, ['buttons', 'sample_values'], true)) {
                        if ($value !== $incoming && $this->normalizeJson($value) !== $this->normalizeJson($incoming)) {
                            return true;
                        }
                    } elseif ($value !== $incoming) {
                        return true;
                    }
                }

                return false;
            }, ARRAY_FILTER_USE_BOTH);
            if ($changed) {
                MessageTemplate::query()->upsert(array_values($changed), ['owner_id', 'name', 'language'],
                    [...$comparisonColumns, 'last_synced_at']);
            }
        }

        return count($normalized);
    }

    private function normalizeJson(?string $json): mixed
    {
        return $this->sortJsonKeys(json_decode($json ?? 'null', true));
    }

    private function sortJsonKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map($this->sortJsonKeys(...), $value);
    }

    private function remoteAttributes(WhatsappConfig $config, array $item): ?array
    {
        $name = $item['name'] ?? null;
        $language = $item['language'] ?? null;
        if (! $name || ! $language) {
            return null;
        }

        $components = collect($item['components'] ?? [])
            ->keyBy(fn (array $component) => strtoupper($component['type'] ?? ''));
        $header = $components->get('HEADER');
        $body = $components->get('BODY');
        $headerType = strtoupper(trim((string) ($header['format'] ?? '')));
        $headerSample = data_get($header, 'example.header_handle.0');
        $samples = $this->examples($body, 'body');
        $headerExamples = $this->examples($header, 'header');
        if ($headerExamples) {
            $samples['_header'] = $headerExamples;
        }
        $category = $item['category'] ?? 'UTILITY';
        if ($category === 'AUTHENTICATION') {
            $samples['_authentication'] = [
                'add_security_recommendation' => (bool) ($body['add_security_recommendation'] ?? false),
                'code_expiration_minutes' => $components->get('FOOTER')['code_expiration_minutes'] ?? null,
            ];
        }
        $unsupported = $components->keys()->diff(['HEADER', 'BODY', 'FOOTER', 'BUTTONS'])->values()->all();
        if ($unsupported) {
            $samples['_unsupported'] = $unsupported;
        }

        return [
            'owner_id' => $config->owner_id,
            'name' => $name,
            'language' => $language,
            'category' => $category,
            'status' => self::status($item['status'] ?? '') ?? 'PENDING',
            'meta_template_id' => $item['id'] ?? null,
            'body_text' => $body['text'] ?? ($category === 'AUTHENTICATION' ? 'Your verification code is {{1}}.' : null),
            'header_type' => $headerType ?: (isset($header['text']) ? 'TEXT' : null),
            'header_content' => $header['text'] ?? null,
            'header_handle' => is_scalar($headerSample) ? (string) $headerSample : null,
            'footer_text' => $components->get('FOOTER')['text'] ?? null,
            'buttons' => $components->get('BUTTONS')['buttons'] ?? null,
            'sample_values' => $samples ?: null,
            'submission_error' => null,
            'rejection_reason' => MetaApiException::safeTemplateText($item['rejected_reason'] ?? $item['rejection_reason'] ?? null),
            'quality_score' => self::quality($item['quality_score'] ?? null),
            'last_synced_at' => now(),
        ];
    }

    private function examples(?array $component, string $type): array
    {
        $example = $component['example'] ?? [];
        $key = $type.'_text';
        if (is_array($named = $example[$key.'_named_params'] ?? null)) {
            $samples = [];
            foreach ($named as $entry) {
                if (is_string($entry['param_name'] ?? null) && is_string($entry['example'] ?? null)) {
                    $samples[$entry['param_name']] = $entry['example'];
                }
            }
            return $samples;
        }

        $positionals = $key === 'body_text' ? ($example[$key][0] ?? []) : ($example[$key] ?? []);
        $names = TemplateSendBuilder::placeholders($component['text'] ?? null);
        $samples = [];
        foreach ($names as $index => $name) {
            if (is_string($positionals[$index] ?? null)) {
                $samples[$name] = $positionals[$index];
            }
        }

        return $samples;
    }

    public function syncFromWebhook(WhatsappConfig $config, string $field, array $value): void
    {
        try {
            $id = $value['message_template_id'] ?? null;
            if ((! is_string($id) && ! is_int($id)) || ! ctype_digit((string) $id)) {
                return;
            }

            $id = (string) $id;
            $updates = $this->webhookUpdates($field, $value);
            $componentsChanged = $field === 'message_template_components_update';
            if ($updates === [] && ! $componentsChanged) {
                return;
            }

            $name = $value['message_template_name'] ?? null;
            $language = $value['message_template_language'] ?? null;
            $template = MessageTemplate::where('owner_id', $config->owner_id)->where('meta_template_id', $id)->first();
            if ($componentsChanged || (($updates['status'] ?? null) === 'APPROVED' && ! $template?->body_text)) {
                $remote = $this->meta->fetchTemplate($config, $id);
                if ((string) ($remote['id'] ?? '') !== $id || ! is_array($remote['components'] ?? null)) {
                    throw new RuntimeException('Meta did not return the expected template components.');
                }

                $template = $this->syncRemoteItem($config, $remote);
                if ($componentsChanged) {
                    return;
                }
            }

            if (! $template && is_string($name) && preg_match('/\A[a-z0-9_]{1,255}\z/', $name)) {
                $template = MessageTemplate::firstOrCreate(
                    ['owner_id' => $config->owner_id, 'name' => $name, 'language' => $language ?: 'en_US'],
                    ['owner_id' => $config->owner_id, 'meta_template_id' => $id, 'body_text' => '', ...$updates],
                );
            }

            if (! $template || (string) $template->meta_template_id !== $id
                || ($name && $template->name !== $name) || ($language && $template->language !== $language)) {
                return;
            }

            $template->update($updates);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function webhookUpdates(string $field, array $value): array
    {
        try {
            if ($field === 'message_template_quality_update') {
                return ['quality_score' => self::quality($value['new_quality_score'] ?? null)];
            }

            $status = self::status((string) ($value['event'] ?? ''));
            if ($status === null) {
                return [];
            }

            $updates = ['status' => $status];
            if ($status === 'REJECTED') {
                $updates['rejection_reason'] = MetaApiException::safeTemplateText($value['reason'] ?? null) ?: 'Rejected by Meta';
                $updates['submission_error'] = null;
            } elseif (in_array($status, ['APPROVED', 'PENDING'], true)) {
                $updates['rejection_reason'] = null;
                $updates['submission_error'] = null;
            }

            return $updates;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
