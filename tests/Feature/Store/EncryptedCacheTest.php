<?php

use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Redis\Connections\PredisConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use SiteSource\PolymorphicSettings\SettingsStore;

// An encrypted setting's plaintext is never written to the cache store: the cache holds its ciphertext, and the
// purge command removes what v0.1.3 and earlier cached in plaintext.

const SECRET = 'sk-live-plaintext-4242';

beforeEach(function () {
    Schema::create('cache', function (Blueprint $table) {
        $table->string('key')->primary();
        $table->mediumText('value');
        $table->integer('expiration');
    });
    config()->set('cache.stores.database', ['driver' => 'database', 'table' => 'cache', 'connection' => null, 'lock_connection' => null]);
    config()->set('polymorphic-settings.cache.store', 'database');
    $this->store = new SettingsStore;
});

/** Every value in the database cache store, as stored. */
function cachedValues(): array
{
    return DB::table('cache')->pluck('value', 'key')->all();
}

it('caches an encrypted setting as ciphertext only, and still returns its value', function () {
    $this->store->put('api_key', SECRET, encrypted: true);

    expect($this->store->get('api_key'))->toBe(SECRET)
        ->and($this->store->get('api_key'))->toBe(SECRET);

    $cached = cachedValues();
    expect(array_keys($cached))->toBe([Cache::store('database')->getStore()->getPrefix().'polymorphic-settings:*:api_key']);
    foreach ($cached as $value) {
        expect($value)->not->toContain(SECRET)
            ->and(str_contains(base64_decode($value, true) ?: '', SECRET))->toBeFalse();
    }
});

it('serves a cached encrypted setting without reading the database', function () {
    $this->store->put('api_key', SECRET, encrypted: true);
    $this->store->get('api_key');

    DB::flushQueryLog();
    DB::enableQueryLog();
    $value = $this->store->get('api_key');
    $queries = array_filter(DB::getQueryLog(), fn (array $q) => ! str_contains($q['query'], '"cache"'));
    DB::disableQueryLog();

    expect($value)->toBe(SECRET)->and($queries)->toBe([]);
});

it('never serves an entry cached by v0.1.3, which held the decrypted value, and replaces it', function () {
    $this->store->put('api_key', SECRET, encrypted: true);
    Cache::store('database')->forever('polymorphic-settings:*:api_key', ['value' => 'stale-plaintext']);

    expect($this->store->get('api_key'))->toBe(SECRET);
    foreach (cachedValues() as $value) {
        expect($value)->not->toContain('stale-plaintext')->and($value)->not->toContain(SECRET);
    }
});

it('purges every cached setting, including entries for rows that no longer exist', function () {
    $this->store->put('api_key', SECRET, encrypted: true);
    $this->store->put('theme', 'dark');
    $repository = Cache::store('database');
    $repository->forever('polymorphic-settings:*:api_key', ['value' => SECRET]);
    $repository->forever('polymorphic-settings:*:theme', ['value' => 'dark']);
    $repository->forever('polymorphic-settings:*:deleted_key', ['value' => 'old-plaintext']);
    $repository->forever('unrelated_key', 'kept');

    $this->artisan('polymorphic-settings:purge-cache')
        ->expectsOutput('Purged the polymorphic settings cache: 2 setting key(s) forgotten.')
        ->expectsOutput('Database store: 1 row(s) under the package prefix deleted.')
        ->assertSuccessful();

    expect(array_keys(cachedValues()))->toBe([$repository->getStore()->getPrefix().'unrelated_key'])
        ->and($this->store->get('api_key'))->toBe(SECRET);
});

it('purges a store it cannot list by forgetting each setting row\'s key', function () {
    config()->set('polymorphic-settings.cache.store', 'array');
    $this->store->put('api_key', SECRET, encrypted: true);
    Cache::store('array')->forever('polymorphic-settings:*:api_key', ['value' => SECRET]);

    $this->artisan('polymorphic-settings:purge-cache')->assertSuccessful();

    expect(Cache::store('array')->has('polymorphic-settings:*:api_key'))->toBeFalse();
});

it('purges a file store, whose keys are hashed, by flushing it once', function () {
    $dir = sys_get_temp_dir().'/ps-file-cache-'.bin2hex(random_bytes(4));
    config()->set('cache.stores.file', ['driver' => 'file', 'path' => $dir]);
    config()->set('polymorphic-settings.cache.store', 'file');
    Cache::store('file')->forever('polymorphic-settings:*:deleted_key', ['value' => 'old-plaintext']);

    $this->artisan('polymorphic-settings:purge-cache')
        ->expectsOutput('File store: names its files by a hash of the key, so the whole store was flushed.')
        ->assertSuccessful();

    expect(Cache::store('file')->has('polymorphic-settings:*:deleted_key'))->toBeFalse();
    File::deleteDirectory($dir);
});

it('purges a redis store by scanning the package prefix, without the connection or store prefix doubling', function () {
    $deleted = [];
    $connection = Mockery::mock(PredisConnection::class);
    $connection->shouldReceive('getOptions')->andReturn((object) ['prefix' => 'app:']);
    $connection->shouldReceive('scan')->once()->with('0', ['match' => 'app:cache_polymorphic-settings:*', 'count' => 1000])
        ->andReturn(['0', ['app:cache_polymorphic-settings:*:deleted_key', 'app:cache_polymorphic-settings:team:7:old']]);
    $connection->shouldReceive('del')->andReturnUsing(function (string $key) use (&$deleted) {
        $deleted[] = $key;

        return 1;
    });
    $redis = Mockery::mock(RedisFactory::class);
    $redis->shouldReceive('connection')->andReturn($connection);
    Cache::extend('fake-redis', fn () => Cache::repository(new RedisStore($redis, 'cache_')));
    config()->set('cache.stores.fake-redis', ['driver' => 'fake-redis']);
    config()->set('polymorphic-settings.cache.store', 'fake-redis');

    $this->artisan('polymorphic-settings:purge-cache')
        ->expectsOutput('Redis store: 2 key(s) under the package prefix forgotten.')
        ->assertSuccessful();

    expect($deleted)->toBe(['cache_polymorphic-settings:*:deleted_key', 'cache_polymorphic-settings:team:7:old']);
});
