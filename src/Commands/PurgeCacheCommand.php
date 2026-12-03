<?php

namespace SiteSource\PolymorphicSettings\Commands;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Console\Command;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\Connections\PredisConnection;
use Illuminate\Support\Facades\Cache;
use SiteSource\PolymorphicSettings\Models\Setting;
use SiteSource\PolymorphicSettings\SettingsStore;

/**
 * Delete every cached setting from the configured cache store. v0.1.3 and earlier cached an encrypted setting's
 * decrypted value; run this once after upgrading so none of those entries remain.
 *
 * Any store: the cache key of every settings row is forgotten. Then, to catch entries for rows that no longer exist:
 * - a database store deletes every key under the package's prefix;
 * - a redis store scans for every key under the package's prefix and forgets each;
 * - a file store names its files by a hash of the key, so no prefix can be found: the whole store is flushed, once;
 * - any other store can't be listed; the command says so.
 */
class PurgeCacheCommand extends Command
{
    public $signature = 'polymorphic-settings:purge-cache';

    public $description = 'Delete every cached polymorphic setting from the configured cache store';

    public function handle(): int
    {
        $repository = Cache::store(config('polymorphic-settings.cache.store'));
        $forgotten = 0;

        Setting::query()->select(['scope_key', 'key'])->orderBy('scope_key')->orderBy('key')
            ->each(function (Setting $setting) use ($repository, &$forgotten): void {
                $repository->forget(SettingsStore::cacheKeyFor($setting->scope_key, $setting->key));
                $forgotten++;
            });

        $store = $repository->getStore();
        $this->info("Purged the polymorphic settings cache: {$forgotten} setting key(s) forgotten.");

        if ($store instanceof DatabaseStore) {
            $pattern = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $store->getPrefix().SettingsStore::cachePrefix().':').'%';
            $table = $store->getConnection()->table((string) config('cache.stores.'.$this->storeName().'.table', 'cache'));
            $swept = $table->whereRaw($table->getGrammar()->wrap('key').' like ? escape ?', [$pattern, '!'])->delete();
            $this->info("Database store: {$swept} row(s) under the package prefix deleted.");
        } elseif ($store instanceof RedisStore) {
            $swept = 0;
            foreach ($this->redisKeys($store) as $key) {
                $repository->forget($key);
                $swept++;
            }
            $this->info("Redis store: {$swept} key(s) under the package prefix forgotten.");
        } elseif ($store instanceof FileStore) {
            if (! $repository->flush()) {
                $this->error('File store: names its files by a hash of the key, so it was to be flushed, but the flush failed.');

                return self::FAILURE;
            }
            $this->warn('File store: names its files by a hash of the key, so the whole store was flushed.');
        } else {
            $this->warn('This cache store can\'t be listed: entries for settings rows that no longer exist stay until they expire. Flush the store to remove them.');
        }

        return self::SUCCESS;
    }

    /**
     * Every key in the redis store under the package's prefix, without the connection's or the store's own prefix, as
     * the store's forget() takes it. SCAN, never KEYS or FLUSHDB: the database may hold other data.
     *
     * @return list<string>
     */
    private function redisKeys(RedisStore $store): array
    {
        $connection = $store->connection();
        if (! $connection instanceof PhpRedisConnection && ! $connection instanceof PredisConnection) {
            return [];
        }
        $connectionPrefix = $connection instanceof PhpRedisConnection
            ? (string) $connection->client()->_prefix('')
            // @phpstan-ignore method.notFound (predis is optional here; Laravel's RedisStore::currentTags() reads it the same way)
            : (string) ($connection->getOptions()->prefix ?: '');
        $scanAddsPrefix = $connection instanceof PhpRedisConnection && defined('Redis::SCAN_PREFIX')
            && $connection->client()->getOption(\Redis::OPT_SCAN) === \Redis::SCAN_PREFIX;
        $ours = $store->getPrefix().SettingsStore::cachePrefix().':';
        $match = ($scanAddsPrefix ? '' : $connectionPrefix).str_replace(['*', '?', '['], ['\\*', '\\?', '\\['], $ours).'*';
        $start = $connection instanceof PhpRedisConnection && version_compare((string) phpversion('redis'), '6.1.0', '>=') ? null : '0';

        $keys = [];
        $cursor = $start;
        do {
            $result = $connection->scan($cursor, ['match' => $match, 'count' => 1000]);
            if (! is_array($result) || ! is_array($result[1] ?? null)) {
                break;
            }
            [$cursor, $chunk] = $result;
            foreach ($chunk as $key) {
                $key = (string) $key;
                if (str_starts_with($key, $connectionPrefix.$store->getPrefix())) {
                    $keys[] = substr($key, strlen($connectionPrefix.$store->getPrefix()));
                }
            }
        } while ((string) $cursor !== (string) $start);

        return array_values(array_unique($keys));
    }

    private function storeName(): string
    {
        return (string) (config('polymorphic-settings.cache.store') ?? config('cache.default'));
    }
}
