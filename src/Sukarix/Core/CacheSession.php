<?php

declare(strict_types=1);

namespace Sukarix\Core;

/** Expire server-side data independently of the browser cookie lifetime. */
final class CacheSession extends \Session
{
    public function __construct(private readonly int $lifetime, ?callable $onSuspect = null, ?string $key = null)
    {
        parent::__construct($onSuspect, $key);
    }

    public function read(string $id): string|false
    {
        $data = parent::read($id);
        // An old entry can have no TTL, or a longer TTL than the current policy.
        // Check the record F3 already loaded before returning any session data.
        if ('' !== $data && (int) ($this->_data['stamp'] ?? 0) <= time() - $this->lifetime) {
            $this->_data = [];

            return '';
        }

        return $data;
    }

    public function write(string $id, string $data): bool
    {
        $key = $id . '.@';
        // Cache::set retains the original TTL, including zero on legacy entries.
        $metadata = $this->_cache->exists($key);
        if (false !== $metadata && $metadata[1] !== $this->lifetime) {
            $this->_cache->clear($key);
        }

        return (bool) $this->_cache->set($key, [
            'ip'    => $this->_ip,
            'agent' => $this->_agent,
            'stamp' => time(),
            'data'  => $data,
        ], $this->lifetime);
    }

    public function gc(int $max_lifetime): int
    {
        // F3 resets the entire Redis session namespace during random PHP GC.
        // TTLs expire individual entries. Scheduled cleanup collects legacy data.
        return 0;
    }
}
