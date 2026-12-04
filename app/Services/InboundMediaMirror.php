<?php

// Ye file incoming attachments ki local copy save aur read karna ke liye hai.

namespace App\Services;

use App\Models\Message;
use App\Models\WhatsappConfig;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class InboundMediaMirror
{
    private const MAX_BYTES = 16 * 1024 * 1024;

    public function __construct(private MetaCloudApiService $meta) {}

    public function store(Message $message, WhatsappConfig $config): void
    {
        try {
            $mediaId = (string) $message->media_url;
            if ((int) $message->owner_id !== (int) $config->owner_id || ! ctype_digit($mediaId)) {
                return;
            }

            try {
                $asset = $this->meta->downloadMessageMedia($config, $mediaId, $message->content_type, self::MAX_BYTES);
                $stream = $asset['body']->detach();
                if (! is_resource($stream)) {
                    Log::warning('whatsapp.inbound_media.storage_failed', ['message_id' => $message->id]);

                    return;
                }

                try {
                    if (! Storage::disk('local')->put($this->path($message), $stream)) {
                        Log::warning('whatsapp.inbound_media.storage_failed', ['message_id' => $message->id]);
                    }
                } finally {
                    fclose($stream);
                }
            } catch (Throwable $caughtException) {
                \App\Support\BackendExceptionLog::write($caughtException, __METHOD__);
                Log::warning('whatsapp.inbound_media.mirror_failed', ['message_id' => $message->id]);
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function read(Message $message): ?array
    {
        try {
            if ($message->sender_type !== 'customer') {
                return null;
            }

            $disk = Storage::disk('local');
            $path = $this->path($message);
            if (! $disk->exists($path)) {
                $path = "whatsapp/inbound/{$message->id}";
                if (! $disk->exists($path)) {
                    return null;
                }
            }

            $body = $disk->readStream($path);
            if ($body === null) {
                return null;
            }

            return [
                'body' => Utils::streamFor($body),
                'mime_type' => $message->media_type ?: $disk->mimeType($path),
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function deleteByMessageId(int|string $messageId): void
    {
        try {
            $disk = Storage::disk('local');
            $ownerId = \App\Support\AccountContext::currentOwnerId();
            if ($ownerId !== null) {
                $disk->delete("workspaces/{$ownerId}/whatsapp/inbound/{$messageId}");
            }
            $path = "whatsapp/inbound/{$messageId}";

            if ($disk->exists($path) && ! $disk->delete($path)) {
                Log::warning('whatsapp.inbound_media.delete_failed', ['message_id' => $messageId]);
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function path(Message $message): string
    {
        try {
            return "workspaces/{$message->owner_id}/whatsapp/inbound/{$message->id}";
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
