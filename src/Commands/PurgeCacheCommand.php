<?php

namespace SiteSource\PolymorphicSettings\Commands;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use SiteSource\PolymorphicSettings\Models\Setting;
use SiteSource\PolymorphicSettings\SettingsStore;

/**
 * Delete every cached setting from the configured cache store. v0.1.3 and earlier cached an encrypted setting's
 * decrypted value; run this once after upgrading so none of those entries remain.
 *
 * Any store: the cache key of every settings row is forgotten. A database store: every key under the package's
 * prefix is deleted too, which also catches entries for rows that no longer exist.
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
        $swept = 0;
        if ($store instanceof DatabaseStore) {
            $pattern = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $store->getPrefix().SettingsStore::cachePrefix().':').'%';
            $table = $store->getConnection()->table((string) config('cache.stores.'.$this->storeName().'.table', 'cache'));
            $swept = $table->whereRaw($table->getGrammar()->wrap('key').' like ? escape ?', [$pattern, '!'])->delete();
        }

        $this->info("Purged the polymorphic settings cache: {$forgotten} setting key(s) forgotten, {$swept} database cache row(s) deleted.");

        return self::SUCCESS;
    }

    private function storeName(): string
    {
        return (string) (config('polymorphic-settings.cache.store') ?? config('cache.default'));
    }
}
