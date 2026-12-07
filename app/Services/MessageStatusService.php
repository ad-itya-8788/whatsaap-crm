<?php

// Ye file Meta delivery updates apply aur buffer karna ke liye hai.

namespace App\Services;

use App\Models\BroadcastRecipient;
use App\Models\Message;
use App\Models\PendingMessageStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class MessageStatusService
{
    private const STATUSES = ['accepted', 'sent', 'delivered', 'read', 'failed'];

    public function __construct(private RealtimeBroadcaster $realtime) {}

    public function callbackReference(Message $message): string
    {
        $id = (string) $message->id;
        $signature = hash_hmac('sha256', "whatsapp-message:{$message->owner_id}:{$id}", config('app.key'));

        return "crm:{$id}:{$signature}";
    }

    public function applyCorrelated(string $wamid, array $statusData, int $ownerId, string $phoneNumberId): bool
    {
        $reference = $statusData['biz_opaque_callback_data'] ?? null;
        if (! is_string($reference) || ! preg_match('/^crm:([1-9][0-9]{0,18}):[a-f0-9]{64}$/D', $reference, $matches)
            || ! in_array($statusData['status'] ?? null, ['sent', 'delivered', 'read', 'failed'], true)) {
            return false;
        }

        return DB::transaction(function () use ($matches, $reference, $wamid, $statusData, $ownerId, $phoneNumberId) {
            $message = Message::query()->where('owner_id', $ownerId)->lockForUpdate()->find($matches[1]);
            if (! $message || $message->sender_type === 'customer'
                || ($message->meta['phone_number_id'] ?? null) !== $phoneNumberId
                || ! hash_equals($this->callbackReference($message), $reference)
                || ($message->message_id && $message->message_id !== $wamid)) {
                return false;
            }

            if (! $message->message_id) {
                $message->update(['message_id' => $wamid]);
            }
            $this->apply($message, $statusData);

            return true;
        });
    }

    public function apply(Message $message, array $statusData): void
    {
        try {
            $status = $statusData['status'] ?? null;
            if (! in_array($status, self::STATUSES, true)) {
                return;
            }

            $statusAt = ! empty($statusData['timestamp'])
                ? Carbon::createFromTimestamp((int) $statusData['timestamp'])
                : null;
            $updates = ['status' => $status];

            if (! empty($statusData['errors'][0])) {
                $updates['error_code'] = $statusData['errors'][0]['code'] ?? null;
                $updates['error_title'] = $statusData['errors'][0]['title'] ?? null;
                $updates['error_details'] = $statusData['errors'][0]['message']
                    ?? ($statusData['errors'][0]['error_data']['details'] ?? null);
            } elseif ($status !== 'failed') {
                $updates['error_code'] = null;
                $updates['error_title'] = null;
                $updates['error_details'] = null;
            }

            if ($statusAt) {
                $updates['provider_timestamp'] = $statusAt;
            }

            if ($status === 'accepted') {
                if ($message->message_id && $message->sender_type !== 'customer') {
                    ApiMessageTracking::applyProviderStatus($message->message_id, $status, $updates, $message);
                }
                return;
            }

            $changed = DB::transaction(function () use ($message, $updates, $status, $statusAt) {
                $current = Message::query()->lockForUpdate()->find($message->id);
                if (! $current || $current->sender_type === 'customer') {
                    return null;
                }

                $rank = ['sent' => 1, 'failed' => 2, 'delivered' => 3, 'read' => 4];
                $currentRank = $rank[$current->status] ?? 0;
                $newRank = $rank[$status];
                $older = $statusAt && $current->provider_timestamp && $statusAt->lt($current->provider_timestamp);
                if ($statusAt && in_array($status, ['sent', 'delivered', 'read'], true)) {
                    $meta = $current->meta ?? [];
                    $key = $status.'_at';
                    if (empty($meta[$key]) || $statusAt->lt(Carbon::parse($meta[$key]))) {
                        $meta[$key] = $statusAt->toISOString();
                        $current->meta = $meta;
                    }
                }
                if ($newRank < $currentRank || ($older && $newRank <= $currentRank)) {
                    if ($current->isDirty('meta')) {
                        $current->save();

                        return $current;
                    }

                    return null;
                }

                if ($status === 'failed' && ($current->meta['source'] ?? null) === 'api_enquiry') {
                    $updates['error_title'] = 'Delivery failed';
                    $updates['error_details'] = ApiMessageTracking::DELIVERY_FAILURE;
                }
                if ($current->message_id) {
                    ApiMessageTracking::applyProviderStatus($current->message_id, $status, $updates, $current);
                }
                $current->fill($updates);
                if (isset($current->meta['api_report_initial_status'])) {
                    $meta = $current->meta;
                    unset($meta['api_report_initial_status']);
                    $current->meta = $meta;
                }
                if (! $current->isDirty()) {
                    return null;
                }

                $current->save();
                $this->syncBroadcastRecipient($current, $status, $updates);

                return $current;
            });

            if ($changed) {
                DB::afterCommit(fn () => $this->realtime->messageStatusChanged($changed));
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function buffer(string $wamid, array $statusData, string $phoneNumberId): void
    {
        try {
            $status = $statusData['status'] ?? null;
            if (! in_array($status, self::STATUSES, true)) {
                return;
            }

            DB::transaction(function () use ($wamid, $status, $statusData, $phoneNumberId) {
                PendingMessageStatus::updateOrCreate(
                    ['wamid' => $wamid, 'status' => $status, 'phone_number_id' => $phoneNumberId],
                    [
                        'status_at' => ! empty($statusData['timestamp'])
                            ? Carbon::createFromTimestamp((int) $statusData['timestamp'])
                            : now(),
                        'error_code' => $statusData['errors'][0]['code'] ?? null,
                        'error_title' => $statusData['errors'][0]['title'] ?? null,
                        'error_details' => $statusData['errors'][0]['message']
                            ?? ($statusData['errors'][0]['error_data']['details'] ?? null),
                    ],
                );
            });
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function flushPending(Message $message): void
    {
        try {
            if (! $message->message_id) {
                return;
            }

            $pending = PendingMessageStatus::where('wamid', $message->message_id)
                ->where('phone_number_id', $message->meta['phone_number_id'] ?? '')
                ->orderBy('status_at')
                ->get();

            foreach ($pending as $item) {
                $this->apply($message, [
                    'status' => $item->status,
                    'timestamp' => $item->status_at?->timestamp,
                    'errors' => [[
                        'code' => $item->error_code,
                        'title' => $item->error_title,
                        'message' => $item->error_details,
                    ]],
                ]);
                PendingMessageStatus::whereKey($item->id)->where('status_at', $item->status_at)->delete();
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function syncBroadcastRecipient(Message $message, string $status, array $updates): void
    {
        try {
            $recipient = BroadcastRecipient::where('message_id', $message->id)->first();
            if (! $recipient) {
                return;
            }

            $recipient->update([
                'status' => $status,
                'error' => $status === 'failed' ? ($updates['error_title'] ?? 'Delivery failed') : null,
                'provider_error' => $status === 'failed' ? [
                    'code' => $updates['error_code'] ?? null,
                    'title' => $updates['error_title'] ?? null,
                    'details' => $updates['error_details'] ?? null,
                ] : null,
            ]);

            app(BroadcastService::class)->refreshCounters($recipient->broadcast);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
