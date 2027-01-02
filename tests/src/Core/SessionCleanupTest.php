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
        (new Session())->cleanupOldSessions();
        foreach ($previous as $key => $value) {
            $f3->set($key, $value);
        }

        clearstatcache();
        $test->expect(!file_exists($expired), 'an expired session is deleted, under the prefix the cache really uses');
        $test->expect(file_exists($live), 'a recent session is kept');
        $test->expect(file_exists($other), 'other entries are kept');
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
