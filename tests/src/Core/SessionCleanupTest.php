<?php

declare(strict_types=1);

namespace Core;

use Sukarix\Core\Session;
use Test\Scenario;

/**
 * @internal
 *
 * @coversNothing
 */
final class SessionCleanupTest extends Scenario
{
    protected $group = 'Core Session cleanup';

    public function testCleanupUsesTheExplicitSqlStore($f3): array
    {
        $test = $this->newTest();
        $db = new \DB\SQL('sqlite::memory:');
        $session = new Session($db, 'custom_sessions', true);
        $db->exec('INSERT INTO custom_sessions (session_id, stamp) VALUES (?, ?), (?, ?)', [
            'old', time() - 7200, 'live', time(),
        ]);

        $test->expect(!$session->cleanup(0), 'an invalid lifetime cannot purge the store');
        $test->expect($session->cleanup(3600), 'SQL cleanup uses the handler supplied to the constructor');
        $test->expect(['live'] === array_column($db->exec('SELECT session_id FROM custom_sessions'), 'session_id'), 'only the expired row is removed');

        return $test->results();
    }

    public function testExpiredLegacySessionsCannotBeRevivedBeforeCleanup($f3): array
    {
        $test  = $this->newTest();
        $cache = \Cache::instance();
        $id    = bin2hex(random_bytes(10));
        $key   = $id . '.@';
        $store = new \Sukarix\Core\CacheSession(3600);

        try {
            $store->write($id, 'private');
            $record = $cache->get($key);
            $cache->clear($key);
            $cache->set($key, $record);
            $test->expect('private' === $store->read($id), 'a recent legacy session is readable');
            $record['stamp'] = time() - 7200;
            $cache->set($key, $record);
            $test->expect('' === $store->read($id), 'an expired record with no TTL is rejected before cleanup');
            $test->expect(!$store->exists('data'), 'stale session metadata is discarded');
            $store->write($id, 'fresh');
            $test->expect('fresh' === $store->read($id), 'the next write starts a fresh session');
        } finally {
            $cache->clear($key);
        }

        return $test->results();
    }

    public function testCacheSessionsAcquireAndRefreshTheirLifetime($f3): array
    {
        $test = $this->newTest();
        $previous = $f3->get('session.lifetime');
        $cache = \Cache::instance();
        $id = bin2hex(random_bytes(10));
        $key = $id . '.@';
        try {
            $f3->set('session.lifetime', 7200);
            $session = new Session(null, 'CACHE');
            $store = (new \ReflectionProperty(Session::class, 'internalSession'))->getValue($session);
            $cache->set($key, ['data' => 'legacy']);
            $test->expect($store->write($id, 'first'), 'a legacy entry can be updated');
            $first = $cache->exists($key);
            $test->expect(7200 === $first[1], 'a browser session acquires the server lifetime');
            $store->write($id, 'second');
            $next = $cache->exists($key);
            $test->expect($next[0] > $first[0] && 7200 === $next[1], 'a write restarts the expiry interval');
            $store->gc(1);
            $test->expect('second' === $store->read($id), 'random PHP collection leaves live data intact');
        } finally {
            $cache->clear($key);
            $f3->set('session.lifetime', $previous);
        }

        return $test->results();
    }

    public function testOnlyExpiredSessionsAreDeletedFromTheCache($f3)
    {
        $test     = $this->newTest();
        $previous = ['session.table' => $f3->get('session.table'), 'SEED' => $f3->get('SEED')];
        $folder   = mb_substr((string) $f3->get('CACHE'), mb_strlen('folder='));
        $prefix   = (string) (new \ReflectionProperty(\Cache::class, 'prefix'))->getValue(\Cache::instance());
        if (!is_dir($folder)) {
            mkdir($folder, 0o775, true);
        }
        $write = static function(string $name, int $age) use ($f3, $folder, $prefix): string {
            $file = $folder . $prefix . '.' . $name;
            file_put_contents($file, $f3->serialize([['data' => '', 'stamp' => time() - $age], microtime(true) - $age, 0]));

            return $file;
        };
        $expired = $write('cleanup-expired.@', 86400 * 30);
        $live    = $write('cleanup-live.@', 10);
        $other   = $write('cleanup.not-a-session', 86400 * 30);

        $f3->set('session.table', 'CACHE');
        // Changed after the cache was loaded, as an application configuration can do
        $f3->set('SEED', 'configured_later');
        $previous['session.cleanup_prefixes'] = $f3->get('session.cleanup_prefixes');
        $web = 'web-' . bin2hex(random_bytes(6));
        $f3->set('session.cleanup_prefixes', [$web, '*']);
        $legacy = $folder . $web . '.legacy.@';
        $unrelated = $folder . 'other-' . $web . '.legacy.@';
        $broken = $folder . $web . '.broken.@';
        copy($expired, $legacy);
        copy($expired, $unrelated);
        file_put_contents($broken, 'incomplete');
        (new Session())->cleanupOldSessions();
        foreach ($previous as $key => $value) {
            $f3->set($key, $value);
        }

        clearstatcache();
        $test->expect(!file_exists($expired), 'an expired session is deleted, under the prefix the cache really uses');
        $test->expect(file_exists($live), 'a recent session is kept');
        $test->expect(file_exists($other), 'other entries are kept');
        $test->expect(!file_exists($legacy), 'a configured web prefix is collected from CLI');
        $test->expect(file_exists($unrelated), 'wildcards cannot include other tenants');
        $test->expect(file_exists($broken), 'malformed entries are skipped');
        unlink($unrelated);
        unlink($broken);
        unlink($live);
        unlink($other);

        return $test->results();
    }

    public function testACommandLineRunStoresNoSession($f3)
    {
        $test  = $this->newTest();
        $table = $f3->get('session.table');
        $f3->set('session.table', 'CACHE');
        $session = new class extends Session {
            protected function isCommandLineRun(): bool
            {
                return true;
            }
        };
        $f3->set('session.table', $table);

        // Written through the handler PHP calls: the runner has sent output, so no session can start here
        $store = (new \ReflectionProperty(Session::class, 'internalSession'))->getValue($session);
        $id    = 'cli-probe-' . bin2hex(random_bytes(8));
        $store->write($id, 'probe');

        $test->expect([] === (glob(mb_substr((string) $f3->get('CACHE'), mb_strlen('folder=')) . '*' . $id . '.@') ?: []), 'nothing is written to the store');

        return $test->results();
    }
}
