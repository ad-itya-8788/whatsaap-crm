<?php

// Ye file Meta template status updates sync karna ke liye hai.

namespace App\Services;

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
                'DRAFT', 'PENDING', 'APPROVED', 'REJECTED', 'PAUSED', 'DISABLED', 'IN_APPEAL', 'PENDING_DELETION' => $status,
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

            return MessageTemplate::updateOrCreate(
                ['owner_id' => $config->owner_id, 'name' => $name, 'language' => $language],
                [
                    'owner_id' => $config->owner_id,
                    'user_id' => $config->user_id,
                    'category' => $item['category'] ?? 'UTILITY',
                    'status' => self::status($item['status'] ?? '') ?? 'PENDING',
                    'meta_template_id' => $item['id'] ?? null,
                    'body_text' => $body['text'] ?? null,
                    'header_type' => $headerType ?: (isset($header['text']) ? 'TEXT' : null),
                    'header_content' => $header['text'] ?? null,
                    'header_handle' => is_scalar($headerSample) ? (string) $headerSample : null,
                    'footer_text' => $components->get('FOOTER')['text'] ?? null,
                    'buttons' => $components->get('BUTTONS')['buttons'] ?? null,
                    'sample_values' => isset($body['example']['body_text'])
                        ? array_values($body['example']['body_text'])
                        : null,
                    'rejection_reason' => $item['rejection_reason'] ?? null,
                    'quality_score' => self::quality($item['quality_score'] ?? null),
                    'last_synced_at' => now(),
                ],
            );
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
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
                    ['owner_id' => $config->owner_id, 'meta_template_id' => $id, 'user_id' => $config->user_id, 'body_text' => '', ...$updates],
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
                $updates['rejection_reason'] = $value['reason'] ?? 'Rejected by Meta';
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
