<?php

namespace App\Services;

use App\Jobs\DispatchBroadcastRecipients;
use App\Jobs\SendBroadcastRecipient;
use App\Jobs\SendInboxMessage;
use App\Support\BackendExceptionLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class MessageQueueJobs
{
    public static function payload(string $connection, ?string $queue, array $payload): array
    {
        $job = $payload['data']['command'] ?? null;
        $identity = match (true) {
            $job instanceof DispatchBroadcastRecipients => ['owner' => $job->ownerId, 'broadcast' => $job->broadcastId],
            $job instanceof SendBroadcastRecipient => ['owner' => $job->ownerId, 'broadcast' => $job->broadcastId ?? null, 'recipient' => $job->recipientId],
            $job instanceof SendInboxMessage => ['owner' => $job->ownerId, 'message' => $job->messageId],
            default => null,
        };

        return $identity === null ? [] : ['crm_message_queue' => $identity];
    }

    public static function changed(int $owner, ?string $kind = null, ?int $id = null, ?string $status = null, array $recipients = []): void
    {
        if (! in_array(config('broadcasting.default'), ['reverb', 'pusher'], true)) {
            return;
        }

        $recipient = $recipients ? compact('recipients') : ($kind !== null && $id !== null ? compact('kind', 'id', 'status') : null);
        DB::afterCommit(function () use ($owner, $recipient): void {
            try {
                if ($recipient !== null || Cache::add("message-queue-signal:$owner", true, 1)) {
                    event(new \App\Events\MessageQueueChanged($owner, $recipient));
                }
            } catch (\Throwable $error) {
                BackendExceptionLog::write($error, __METHOD__);
            }
        });
    }

    public static function recordActivity(string $connection, string $queue): void
    {
        try {
            if (! Cache::add("message-queue-activity-limit:$connection:$queue", true, 5)) {
                return;
            }
            Cache::store('database')->put("message-queue-activity:$connection:$queue", now()->toIso8601String(), now()->addDay());
        } catch (\Throwable $error) {
            BackendExceptionLog::write($error, __METHOD__);
        }
    }

    public static function removeBroadcast(int $owner, int $broadcast): void
    {
        self::remove($owner, broadcast: $broadcast);
    }

    public static function remove(int $owner, ?int $broadcast = null, array $recipients = [], array $messages = []): void
    {
        if ($broadcast === null && ! $recipients && ! $messages) {
            return;
        }

        $connections = collect(config('queue.connections'))->filter(fn ($config) => $config['driver'] === 'database')
            ->unique(fn ($config) => ($config['connection'] ?? DB::getDefaultConnection()).':'.$config['table']);

        foreach ($connections as $config) {
            $jobs = DB::connection($config['connection'] ?? null)->table($config['table'])->whereNull('reserved_at');
            $classes = [];
            if ($broadcast !== null) {
                $classes[] = 'DispatchBroadcastRecipients';
            }
            if ($broadcast !== null || $recipients) {
                $classes[] = 'SendBroadcastRecipient';
            }
            if ($messages) {
                $classes[] = 'SendInboxMessage';
            }

            (clone $jobs)->where(function ($query) use ($classes): void {
                foreach ($classes as $class) {
                    $query->orWhere('payload', 'like', "%$class%");
                }
            })->select('id', 'payload')->chunkById(500, function ($rows) use ($jobs, $owner, $broadcast, $recipients, $messages): void {
                $matched = [];
                $uploads = [];
                $legacy = [];
                foreach ($rows as $row) {
                    $payload = json_decode($row->payload, true) ?? [];
                    $identity = $payload['crm_message_queue'] ?? self::identity($payload);
                    if (($identity['owner'] ?? null) !== $owner) {
                        continue;
                    }
                    if (($broadcast !== null && ($identity['broadcast'] ?? null) === $broadcast)
                        || in_array($identity['recipient'] ?? null, $recipients, true)
                        || in_array($identity['message'] ?? null, $messages, true)) {
                        $matched[] = $row->id;
                        if (isset($identity['message']) && ($file = self::identity($payload)['file'] ?? null)) {
                            $uploads[] = $file;
                        }
                    } elseif ($broadcast !== null && empty($identity['broadcast']) && isset($identity['recipient'])) {
                        $legacy[$row->id] = $identity['recipient'];
                    }
                }
                if ($legacy) {
                    $ids = DB::table('broadcast_recipients')->where('owner_id', $owner)->where('broadcast_id', $broadcast)
                        ->whereIn('id', array_values($legacy))->pluck('id')->map(fn ($id) => (int) $id)->all();
                    $matched = array_merge($matched, array_keys(array_intersect($legacy, $ids)));
                }
                if ($matched) {
                    (clone $jobs)->whereIn('id', $matched)->delete();
                }
                if ($uploads) {
                    DB::afterCommit(fn () => \Illuminate\Support\Facades\Storage::disk('local')->delete($uploads));
                }
            });
        }
    }

    private static function identity(array $payload): array
    {
        $identity = $payload['crm_message_queue'] ?? [];
        $class = $payload['data']['commandName'] ?? '';
        $command = $payload['data']['command'] ?? '';
        if (! in_array($class, [DispatchBroadcastRecipients::class, SendBroadcastRecipient::class, SendInboxMessage::class], true)
            || ! is_string($command)) {
            return [];
        }
        if ($identity && $class !== SendInboxMessage::class) {
            return $identity;
        }

        try {
            if ($class === SendInboxMessage::class && ! str_starts_with($command, 'O:')) {
                $command = app(\Illuminate\Contracts\Encryption\Encrypter::class)->decrypt($command);
            }
            $job = (array) @unserialize($command, ['allowed_classes' => false, 'max_depth' => 32]);
            if (($job['__PHP_Incomplete_Class_Name'] ?? null) !== $class) {
                return $identity;
            }

            return [
                'owner' => $job['ownerId'] ?? null,
                'broadcast' => $job['broadcastId'] ?? null,
                'recipient' => $job['recipientId'] ?? null,
                'message' => $job['messageId'] ?? null,
                'file' => $job['filePath'] ?? null,
            ];
        } catch (\Throwable) {
            return $identity;
        }
    }
}
