<?php

// Ye file API requests ko WhatsApp messages aur statuses se link karna ke liye hai.

namespace App\Services;

use App\Models\ApiKey;
use App\Models\EnquiryApiLog;
use App\Models\Message;
use Illuminate\Support\Facades\DB;

class ApiMessageTracking
{
    private const RANK = ['queued' => -2, 'processing' => -1, 'cancelled' => 0, 'pending' => 0, 'accepted' => 1, 'sent' => 2, 'failed' => 3, 'delivered' => 4, 'read' => 5];

    public const DELIVERY_FAILURE = 'WhatsApp reported a delivery failure.';

    public static function start(ApiKey $key, string $source, string $reference, array $details): EnquiryApiLog
    {
        try {
            if ($source === 'enquiry') {
                $details['phone'] = '';
                $details['recipient_name'] = null;
            }

            return EnquiryApiLog::firstOrCreate(['owner_id' => $key->owner_id, 'api_key_id' => $key->id, 'enquiry_id' => $reference], $details + [
                'owner_id' => $key->owner_id,
                'source' => $source,
                'application_name' => $key->name,
                'enquiry_type' => '',
                'phone' => '',
                'status' => 'pending',
                'request_method' => 'POST',
                'request_endpoint' => '/api/v1/enquiries',
            ]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public static function finish(EnquiryApiLog $log, ?Message $message, ?string $error = null, ?string $code = null, ?int $httpStatus = null): void
    {
        try {
            DB::transaction(function () use ($log, $message, $error, $code, $httpStatus): void {
                // Use the same lock order as the status webhook.
                if ($message?->id) {
                    $message = Message::query()->lockForUpdate()->find($message->id) ?? $message;
                }
                $log = EnquiryApiLog::query()->lockForUpdate()->find($log->id);
                if (! $log || (! $message && in_array($log->status, ['accepted', 'sent', 'delivered', 'read'], true))) {
                    return;
                }

                $status = $message?->meta['api_report_initial_status'] ?? $message?->status
                    ?? ($message?->message_id ? 'accepted' : ($error ? 'failed' : 'pending'));
                $status = $status === 'sending' ? 'processing' : $status;
                $rank = self::RANK[$status] ?? 0;
                $currentRank = self::RANK[$log->status] ?? 0;
                $at = $message?->provider_timestamp;
                $updates = [
                    'message_id' => $message?->id ?? $log->message_id,
                    'whatsapp_message_id' => $message?->message_id ?? $log->whatsapp_message_id,
                ];
                if ($rank >= $currentRank && ! ($rank === $currentRank && $at && $log->status_at && $at->lt($log->status_at))) {
                    $errorReason = $log->source === 'enquiry'
                        ? ($error ?? match (true) {
                            $status === 'failed' && (string) $message?->error_code === '190' => 'WhatsApp rejected the sender access token. Update the token in WhatsApp Settings before retrying.',
                            $status === 'failed' => self::DELIVERY_FAILURE,
                            $status === 'pending' => 'WhatsApp has not confirmed whether the message was submitted.',
                            default => null,
                        })
                        : ($message?->error_details ?? $error);
                    $updates += [
                        'status' => $status,
                        'status_at' => $at ?? now(),
                        'error_reason' => in_array($status, ['pending', 'failed'], true) ? $errorReason : null,
                        'error_code' => in_array($status, ['pending', 'failed'], true) ? ($message?->error_code ?? $code) : null,
                    ];
                }

                if ($httpStatus !== null) {
                    $updates['http_status'] = $httpStatus;
                }
                $log->update($updates);
            });
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public static function applyProviderStatus(string $wamid, string $status, array $updates, ?Message $message = null): void
    {
        try {
            $meta = $message?->meta ?? [];
            $enquiry = ($meta['source'] ?? null) === 'api_enquiry' && isset($meta['api_key_id'], $meta['enquiry_id'])
                ? ['source' => 'enquiry', 'api_key_id' => $meta['api_key_id'], 'enquiry_id' => $meta['enquiry_id']]
                : null;
            DB::transaction(function () use ($wamid, $status, $updates, $message, $enquiry): void {
                $logs = EnquiryApiLog::query()->where('source', '!=', 'integration_test')->where(function ($query) use ($wamid, $message, $enquiry): void {
                    $query->where('whatsapp_message_id', $wamid);
                    if ($message?->id) {
                        $query->orWhere('message_id', $message->id);
                    }
                    if ($enquiry) {
                        $query->orWhere($enquiry);
                    }
                })->lockForUpdate()->get();
                foreach ($logs as $log) {
                    $rank = self::RANK[$log->status] ?? 0;
                    $incoming = self::RANK[$status];
                    $at = $updates['provider_timestamp'] ?? null;
                    if ($incoming < $rank || ($incoming === $rank && $at && $log->status_at && $at->lt($log->status_at))) {
                        continue;
                    }
                    $log->fill([
                        'status' => $status,
                        'message_id' => $message?->id ?? $log->message_id,
                        'whatsapp_message_id' => $wamid,
                        'status_at' => $at ?? ($incoming === $rank ? $log->status_at : now()),
                        'error_reason' => $status === 'failed'
                            ? ($log->source === 'enquiry' ? self::DELIVERY_FAILURE : ($updates['error_details'] ?? $updates['error_title'] ?? $log->error_reason))
                            : null,
                        'error_code' => $status === 'failed' ? ($updates['error_code'] ?? $log->error_code) : null,
                    ]);
                    if ($log->isDirty()) {
                        $log->save();
                    }
                }
            });
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public static function text(mixed $value, int $max): ?string
    {
        try {
            return is_string($value) ? mb_substr(trim($value), 0, $max) : null;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
