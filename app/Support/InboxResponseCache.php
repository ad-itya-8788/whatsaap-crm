<?php

// Ye file workspace ke Inbox responses short-term cache karna ke liye hai.

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Cache;

final class InboxResponseCache
{
    public static function remember(int $ownerId, string $resource, Closure $load): array
    {
        $store = Cache::store('file');
        $version = $store->get(self::versionKey($ownerId));
        $key = "workspace:{$ownerId}:inbox:response:{$resource}";
        $cached = $store->get($key);

        if (is_array($cached) && $cached['version'] === $version) {
            return $cached['data'];
        }

        $data = $load();
        $store->put($key, ['version' => $version, 'data' => $data], 5);

        return $data;
    }

    public static function invalidate(int $ownerId): void
    {
        Cache::store('file')->put(self::versionKey($ownerId), bin2hex(random_bytes(12)), 86400);
    }

    private static function versionKey(int $ownerId): string
    {
        return "workspace:{$ownerId}:inbox:version";
    }
}
