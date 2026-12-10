<?php

// Ye file reusable template header media store, preview aur upload karna ke liye hai.

namespace App\Services;

use App\Exceptions\MessagingException;
use App\Exceptions\MetaApiException;
use App\Models\MessageTemplate;
use App\Models\WhatsappConfig;
use App\Support\WhatsappMedia;
use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

class TemplateHeaderMediaService
{
    public function __construct(
        private MetaCloudApiService $meta,
        private OutboundWebhookTarget $publicTarget,
    ) {}

    public function save(MessageTemplate $template, ?UploadedFile $file, ?string $url): MessageTemplate
    {
        try {
            $type = $template->mediaHeaderType();
            if (! $template->isApproved() || $type === null) {
                throw new MessagingException('Only an approved image, video, or document template can have reusable header media.');
            }

            if ($file && (! $file->isValid() || $file->getSize() <= 0)) {
                throw new MessagingException('Choose a readable, non-empty header file.');
            }
            if ($file && ($error = WhatsappMedia::uploadError($file, $type))) {
                throw new MessagingException($error);
            }
            if ($url !== null) {
                $this->validateUrl($url, $type);
            }

            $version = $file ? (string) Str::uuid() : null;
            $newPath = $version ? self::objectPath($template->id, $version) : null;
            if ($file) {
                $diskName = self::diskName();
                $stream = fopen($file->getPathname(), 'rb');
                if ($stream === false) {
                    throw new MessagingException('The uploaded header file could not be read.');
                }
                try {
                    $disk = Storage::disk($diskName);
                    $written = $disk->put($newPath, $stream, ['visibility' => 'private']);
                } catch (Throwable $exception) {
                    \App\Support\BackendExceptionLog::write($exception, __METHOD__);
                    $written = false;
                } finally {
                    fclose($stream);
                }
                if (! $written) {
                    throw new MessagingException('Header media storage could not save the file. Ask your administrator to check storage access and try again.', 503);
                }
            }

            try {
                return DB::transaction(function () use ($template, $file, $url, $type, $version) {
                    $current = MessageTemplate::query()->lockForUpdate()->findOrFail($template->id);
                    if (! $current->isApproved() || $current->mediaHeaderType() !== $type) {
                        throw new MessagingException('The template changed. Reload it before saving header media.');
                    }

                    $previous = $current->header_media_version;
                    $current->forceFill([
                        'header_media_url' => $url,
                        'header_media_type' => $file || $url !== null ? $type : null,
                        'header_media_filename' => $file ? Str::limit($file->getClientOriginalName(), 255, '') : null,
                        'header_media_mime' => $file?->getMimeType(),
                        'header_media_version' => $version,
                    ])->save();

                    if ($previous) {
                        DB::afterCommit(function () use ($template, $previous): void {
                            try {
                                Storage::disk(self::diskName())->delete(self::objectPath($template->id, $previous));
                            } catch (Throwable $exception) {
                                \App\Support\BackendExceptionLog::write($exception, __METHOD__);
                            }
                        });
                    }

                    return $current;
                });
            } catch (Throwable $exception) {
                if ($newPath) {
                    try {
                        $disk->delete($newPath);
                    } catch (Throwable $cleanupError) {
                        \App\Support\BackendExceptionLog::write($cleanupError, __METHOD__);
                    }
                }
                throw $exception;
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function resolve(MessageTemplate $template, WhatsappConfig $config): ?array
    {
        try {
            $type = $template->mediaHeaderType();
            if ($type === null) {
                return null;
            }

            if ($template->header_media_configured) {
                if ($template->header_media_url) {
                    $url = (string) $template->header_media_url;
                    $this->validateUrl($url, $type);

                    return ['url' => $url];
                }

                return $this->resolveStored($template, $config);
            }

            $sample = trim((string) $template->header_handle);
            // An approval handle is not a media object. Only try a verified ID or a direct public link.
            if (str_starts_with(strtolower($sample), 'https://')) {
                try {
                    $this->validateUrl($sample, $type);

                    return ['url' => $sample];
                } catch (MessagingException $exception) {
                    \App\Support\BackendExceptionLog::write($exception, __METHOD__);
                    if ($exception->status >= 500) {
                        throw $exception;
                    }

                    throw new MessagingException("Meta's {$type} approval sample is unavailable or expired. Save reusable header media in Templates.");
                }
            }
            if ($sample !== '' && ctype_digit($sample)) {
                if (! $this->mediaIdIsUsable($config, $sample, $type)) {
                    throw new MessagingException("Meta's {$type} approval sample is unavailable or expired. Save reusable header media in Templates.");
                }

                return ['id' => $sample];
            }

            throw new MessagingException("This template needs {$type} header media. Save a file or public HTTPS media URL in Templates.");
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function resolveStored(MessageTemplate $template, WhatsappConfig $config): ?array
    {
        if ($template->mediaHeaderType() === null) {
            return null;
        }

        return $this->storedHeader($template, $config);
    }

    public function refreshStored(MessageTemplate $template, WhatsappConfig $config, string $rejectedId): array
    {
        return $this->storedHeader($template, $config, $rejectedId);
    }

    private function storedHeader(MessageTemplate $template, WhatsappConfig $config, ?string $rejectedId = null): array
    {
        $type = $template->mediaHeaderType();
        if ($type === null || ! $template->hasStoredHeaderMedia()) {
            throw new MessagingException('Upload a reusable header file for this template.', 422, errorCode: 'template_media_unavailable');
        }

        return [
            'id' => $this->storedMediaId($template, $config, $type, $rejectedId),
            'filename' => $template->header_media_filename,
        ];
    }

    public function validateUrl(string $url, string $type): void
    {
        try {
            $key = 'template-header-url:'.hash('sha256', \App\Support\AccountContext::currentOwnerId().'|'.$type.'|'.$url);
            $result = Cache::get($key);
            if ($result === null) {
                try {
                    $this->probeUrl($url, $type);
                    $result = [];
                } catch (MessagingException $exception) {
                    \App\Support\BackendExceptionLog::write($exception, __METHOD__);
                    $result = ['message' => $exception->getMessage(), 'status' => $exception->status];
                }

                Cache::put($key, $result, $result === [] ? now()->addMinutes(5) : now()->addSeconds(30));
            }

            if ($result !== []) {
                throw new MessagingException($result['message'], $result['status']);
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    /**
     * Return the stored file as a readable stream. The caller closes it and owns any supplied temporary path.
     *
     * @return resource
     */
    public function openStoredFile(MessageTemplate $template, ?string $path = null)
    {
        if (! $template->hasStoredHeaderMedia()) {
            throw $this->unavailableStoredFile();
        }

        $disk = Storage::disk(self::diskName());
        $source = $disk->readStream(self::objectPath($template->id, $template->header_media_version));
        if (! is_resource($source)) {
            throw $this->unavailableStoredFile();
        }

        $target = $path === null ? tmpfile() : fopen($path, 'w+b');
        if ($target === false) {
            fclose($source);
            throw new MessagingException('Could not open temporary storage for the header media.', 503, errorCode: 'temporary_unavailable');
        }

        try {
            $limit = WhatsappMedia::maxBytes($template->mediaHeaderType());
            $bytes = stream_copy_to_stream($source, $target, $limit + 1);
            fflush($target);
            $localPath = stream_get_meta_data($target)['uri'];
            if (! $bytes || $bytes > $limit || (new \finfo(FILEINFO_MIME_TYPE))->file($localPath) !== $template->header_media_mime) {
                throw $this->unavailableStoredFile();
            }

            rewind($target);

            return $target;
        } catch (Throwable $exception) {
            fclose($target);
            throw $exception;
        } finally {
            fclose($source);
        }
    }

    public static function diskName(): string
    {
        $disk = config('filesystems.template_media_disk');
        $driver = config("filesystems.disks.{$disk}.driver");
        if (! in_array($driver, ['local', 's3'], true) || $disk === 'public') {
            throw new MessagingException('Private header media storage is not configured. Ask your administrator to configure a private storage disk.', 503);
        }
        if ($driver === 's3' && blank(config("filesystems.disks.{$disk}.bucket"))) {
            throw new MessagingException('Header media storage is missing its S3 bucket. Ask your administrator to set AWS_BUCKET.', 503);
        }

        return $disk;
    }

    public static function objectPath(int $templateId, string $version): string
    {
        if (! Str::isUuid($version)) {
            throw new RuntimeException('Invalid template media version.');
        }

        return "template-headers/{$templateId}/{$version}";
    }

    private function unavailableStoredFile(): MessagingException
    {
        return new MessagingException('The saved header file is unavailable or invalid. Upload it again.', 422, errorCode: 'template_media_unavailable');
    }

    private function storedMediaId(MessageTemplate $template, WhatsappConfig $config, string $type, ?string $rejectedId): string
    {
        try {
            $key = 'template-header-upload:'.hash('sha256', $config->owner_id.'|'.$config->phone_number_id.'|'.$template->header_media_version);
            $id = Cache::get($key);
            if (is_string($id) && $id !== $rejectedId && $this->mediaIdIsUsable($config, $id, $type)) {
                return $id;
            }

            try {
                return Cache::lock($key.':lock', 120)->block(10, function () use ($template, $config, $type, $key, $rejectedId) {
                    try {
                        $id = Cache::get($key);
                        if (is_string($id) && $id !== $rejectedId && $this->mediaIdIsUsable($config, $id, $type)) {
                            return $id;
                        }
                        Cache::forget($key);

                        $stream = $this->openStoredFile($template);
                        try {
                            $id = $this->meta->uploadMessageMediaStream($config, $stream, $template->header_media_filename, $template->header_media_mime);
                        } catch (MetaApiException $exception) {
                            \App\Support\BackendExceptionLog::write($exception, __METHOD__);
                            $status = $this->metaErrorStatus($exception);
                            throw new MessagingException(
                                'WhatsApp could not upload the saved header file.',
                                $status,
                                errorCode: $status >= 500 ? 'temporary_unavailable' : 'template_media_unavailable',
                            );
                        } finally {
                            if (is_resource($stream)) {
                                fclose($stream);
                            }
                        }

                        Cache::put($key, $id, now()->addDays(28));
                        Cache::put($this->mediaIdCacheKey($config, $id, $type), true, now()->addMinutes(5));

                        return $id;
                    } catch (\Throwable $unexpectedError) {
                        \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                        throw $unexpectedError;
                    }
                });
            } catch (LockTimeoutException $caughtException) {
                \App\Support\BackendExceptionLog::write($caughtException, __METHOD__);
                throw new MessagingException('The saved header media is being prepared. Try again shortly.', 503, errorCode: 'temporary_unavailable');
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function mediaIdIsUsable(WhatsappConfig $config, string $id, string $type): bool
    {
        try {
            return Cache::remember($this->mediaIdCacheKey($config, $id, $type), now()->addMinutes(5), function () use ($config, $id, $type) {
                try {
                    try {
                        $metadata = $this->meta->messageMediaMetadata($config, $id);
                    } catch (MetaApiException $exception) {
                        \App\Support\BackendExceptionLog::write($exception, __METHOD__);
                        if (in_array($exception->httpStatus, [400, 404, 410], true)
                            && ! in_array($exception->providerCode, [4, 17, 190, 613], true)) {
                            return false;
                        }

                        throw new MessagingException('WhatsApp could not verify the header media.', 502, errorCode: 'temporary_unavailable');
                    }

                    $size = $metadata['file_size'] ?? null;

                    return (string) ($metadata['id'] ?? '') === $id
                        && WhatsappMedia::supportsMimeType($type, (string) ($metadata['mime_type'] ?? ''))
                        && is_numeric($size) && $size > 0 && $size <= WhatsappMedia::maxBytes($type);
                } catch (\Throwable $unexpectedError) {
                    \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            });
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function mediaIdCacheKey(WhatsappConfig $config, string $id, string $type): string
    {
        try {
            return 'template-header-media-id:'.hash('sha256', $config->owner_id.'|'.$config->phone_number_id.'|'.$type.'|'.$id);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function metaErrorStatus(MetaApiException $exception): int
    {
        try {
            return (in_array($exception->httpStatus, [400, 413, 415, 422], true)
                && ! in_array($exception->providerCode, [4, 17, 190, 613], true)) ? 422 : 502;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function probeUrl(string $url, string $type): void
    {
        try {
            if (! extension_loaded('curl')) {
                throw new MessagingException('This server cannot verify public header URLs. Save a header file instead.');
            }

            $curlOptions = filter_var($url, FILTER_VALIDATE_URL) ? $this->publicTarget->resolve($url) : null;
            if ($curlOptions === null) {
                throw new MessagingException('Enter a publicly accessible HTTPS URL for the header media.');
            }

            try {
                $request = Http::connectTimeout(3)->timeout(8)
                    ->withOptions(['allow_redirects' => false, 'proxy' => '', 'curl' => $curlOptions]);
                $response = $request->head($url);
                if (in_array($response->status(), [403, 405, 501], true)) {
                    $response = $this->getUrlHeaders($request, $url);
                }
            } catch (ConnectionException $caughtException) {
                \App\Support\BackendExceptionLog::write($caughtException, __METHOD__);
                throw new MessagingException('The header media URL could not be reached. Try again shortly or check that the file is publicly accessible.', 502);
            }

            if ($response->serverError() || $response->status() === 429) {
                throw new MessagingException('The header media server is temporarily unavailable. Try again shortly.', 502);
            }
            if (! $response->successful()) {
                throw new MessagingException('The header media URL is unavailable or expired. Use a direct public HTTPS file URL or save a file in Templates.');
            }

            $mimeType = strtolower(trim(explode(';', $response->header('Content-Type'))[0]));
            if (! WhatsappMedia::supportsMimeType($type, $mimeType)) {
                throw new MessagingException("The header media URL must link directly to a supported {$type} file.");
            }
            $size = (int) $response->header('Content-Length');
            if ($response->status() === 206 && preg_match('~/([0-9]+)$~', $response->header('Content-Range'), $matches)) {
                $size = (int) $matches[1];
            }
            if ($size > WhatsappMedia::maxBytes($type)) {
                throw new MessagingException("The {$type} at the header media URL exceeds the WhatsApp size limit.");
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function getUrlHeaders(PendingRequest $request, string $url): Response
    {
        try {
            $headers = null;

            try {
                return $request->withHeaders(['Range' => 'bytes=0-0'])->withOptions([
                    'on_headers' => function (ResponseInterface $response) use (&$headers): void {
                        try {
                            $headers = $response;

                            // Stop the response before reading the body, even when the server ignores Range.
                            throw new RuntimeException('Only the media response headers are needed.');
                        } catch (\Throwable $unexpectedError) {
                            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                            throw $unexpectedError;
                        }
                    },
                ])->get($url);
            } catch (GuzzleRequestException $exception) {
                \App\Support\BackendExceptionLog::write($exception, __METHOD__);
                if ($headers === null) {
                    throw new ConnectionException('Could not get the public media response headers.', 0, $exception);
                }

                return new Response($headers);
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
