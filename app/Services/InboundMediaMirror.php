<?php

// Ye file incoming attachments ki local copy save aur read karna ke liye hai.

namespace App\Services;

use App\Exceptions\MessagingException;
use App\Jobs\DeleteMessageAttachment;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsappConfig;
use App\Support\AccountContext;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class InboundMediaMirror
{
    private const MAX_BYTES = 16 * 1024 * 1024;

    public function __construct(private MetaCloudApiService $meta) {}

    public function storeOutgoing(Message $message, UploadedFile $file): void
    {
        DB::transaction(function () use ($message, $file): void {
            User::query()->lockForUpdate()->findOrFail($message->owner_id);
            $current = Message::query()->lockForUpdate()->findOrFail($message->id);
            $path = $this->outgoingPath((int) $current->owner_id, $current->id);
            $disk = Storage::disk('local');
            $remaining = (int) config('filesystems.outgoing_attachment_quota_bytes') - $file->getSize();
            if ($disk->directoryExists(dirname($path))) {
                foreach (new \FilesystemIterator($disk->path(dirname($path))) as $attachment) {
                    if ($attachment->isFile() && $attachment->getFilename() !== basename($path)) {
                        $size = @filesize($attachment->getPathname());
                        if ($size === false && is_file($attachment->getPathname())) {
                            throw new MessagingException('Could not check the workspace attachment storage.', 503);
                        }
                        $remaining -= (int) $size;
                        if ($remaining < 0) {
                            break;
                        }
                    }
                }
            }
            if ($remaining < 0) {
                throw new MessagingException('This workspace has reached its outgoing attachment storage limit.');
            }

            if (! $disk->putFileAs(dirname($path), $file, basename($path))) {
                throw new MessagingException('Could not save the attachment in CRM storage.', 503);
            }
        });
    }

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
            $disk = Storage::disk('local');
            $incoming = $message->sender_type === 'customer';
            $path = $incoming
                ? $this->path($message)
                : $this->outgoingPath((int) $message->owner_id, $message->id);
            if ($incoming && ! $disk->exists($path)) {
                $path = "whatsapp/inbound/{$message->id}";
            }
            if (! $disk->exists($path)) {
                return null;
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
            $ownerId = AccountContext::currentOwnerId();
            if (! $this->deleteStoredCopies($ownerId, $messageId)) {
                Log::warning('whatsapp.attachment.cleanup_queued', ['message_id' => $messageId, 'owner_id' => $ownerId]);
                DeleteMessageAttachment::dispatch($ownerId, $messageId)->onConnection('database');
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function deleteStoredCopies(?int $ownerId, int|string $messageId): bool
    {
        $paths = ["whatsapp/inbound/{$messageId}"];
        if ($ownerId !== null) {
            $paths[] = "workspaces/{$ownerId}/whatsapp/inbound/{$messageId}";
            $paths[] = $this->outgoingPath($ownerId, $messageId);
        }

        return Storage::disk('local')->delete($paths);
    }

    private function outgoingPath(int $ownerId, int|string $messageId): string
    {
        return "workspaces/{$ownerId}/whatsapp/outbound/{$messageId}";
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
