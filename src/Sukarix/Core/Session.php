<?php

declare(strict_types=1);

namespace Sukarix\Core;

use DB\SQL;
use DB\SQL\Session as SQLSession;
use Session as F3Session;
use Sukarix\Behaviours\HasF3;
use Sukarix\Behaviours\LogWriter;
use Sukarix\Configuration\Environment;
use Sukarix\Models\User;

class Session extends Tailored implements SessionInterface
{
    use HasF3;
    use LogWriter;

    /**
     * Header carrying the CSRF token, for requests that cannot send it as a parameter.
     * Fat-Free normalises header names, so this is the casing it exposes in the hive.
     */
    public const CSRF_HEADER = 'X-Csrf-Token';

    /**
     * Request parameter and form field name carrying the CSRF token.
     */
    public const CSRF_FIELD = 'csrf_token';

    private ?string $sessionTable = null;
    private ?SQL $cleanupDatabase = null;

    protected $internalSession;
    protected $csrfEnabled;
    protected $csrfExpiry;

    /**
     * Session constructor.
     *
     * @param string $table
     * @param bool   $force
     * @param null   $key
     */
    public function __construct(?SQL $db = null, $table = null, $force = false, $key = null)
    {
        Processor::instance()->initialize($this);
        $this->csrfEnabled = $this->f3->get('SECURITY.csrf.enabled');
        $this->csrfExpiry  = $this->f3->get('SECURITY.csrf.expiry');

        if (null === $table) {
            $table = $this->f3->get('session.table') ?? 'sessions';
        }

        if ('CACHE' !== $table && null === $db) {
            $db = \Registry::exists('db') ? \Registry::get('db') : null;
        }

        $this->sessionTable = $table;
        $this->cleanupDatabase = $db;
        $this->initializeSession($db, $table, $force, $key);
    }

    public function cleanupOldSessions(): void
    {
        $lifetime = $this->sessionLifetime();
        $this->logger->notice('Cleaning up old sessions', ['max_lifetime' => $lifetime]);

        $this->cleanup($lifetime);
    }

    public function exists($key): bool
    {
        return $this->internalSession->exists($key);
    }

    public function set($key, $value): void
    {
        $this->f3->set('SESSION.' . $key, $value);
        $this->f3->sync('SESSION');
    }

    /**
     * @param mixed $key
     *
     * @return mixed
     */
    public function get($key)
    {
        return $this->f3->get('SESSION.' . $key);
    }

    /**
     * Deletes the sessions not written for $max seconds.
     *
     * Fat-Free's own collectors are not enough: with a Redis cache it deletes every session,
     * whatever its age, and a command line run has no store to ask.
     *
     * @param $max int
     */
    public function cleanup($max): bool
    {
        if ((int) $max <= 0) {
            return false;
        }
        if ($this->internalSession instanceof SQLSession) {
            $this->internalSession->gc((int) $max);

            return true;
        }

        $table  = $this->sessionTable ?? $this->f3->get('session.table') ?? 'sessions';
        $cutoff = time() - (int) $max;

        if ('CACHE' !== $table) {
            $db = $this->cleanupDatabase ?? (\Registry::exists('db') ? \Registry::get('db') : null);
            if (null === $db) {
                return false;
            }
            $removed = $db->exec('delete from ' . $db->quotekey($table) . ' where stamp < ?', [$cutoff]);
        } elseif (preg_match('/^redis=([^;,]+)/', (string) $this->f3->get('CACHE'), $matches)) {
            $removed = $this->purgeRedisSessions($matches[1], $cutoff);
        } elseif (preg_match('/^folder=(.+)/', (string) $this->f3->get('CACHE'), $matches)) {
            $removed = $this->purgeFolderSessions($matches[1], $cutoff);
        } else {
            return false;
        }

        if (null === $removed || false === $removed) {
            return false;
        }

        $this->logger->notice('Session cleanup completed', ['removed' => $removed]);

        return true;
    }

    public function isLoggedIn(): bool
    {
        return true === $this->get('user.loggedIn');
    }

    public function authorizeUser(User $user): void
    {
        $this->set('user.id', $user->id);
        $this->set('user.role', $user->role);
        $this->set('user.username', $user->username);
        $this->set('user.email', $user->email);
        $this->set('user.loggedIn', true);
        $this->logger->debug("User with id {$user->id} is now logged in");
    }

    /**
     * Clean all information in the session to mark the user as logged out.
     */
    public function revokeUser(): void
    {
        // Backup settings
        $theme        = $this->get('theme');
        $locale       = $this->get('locale');
        $organisation = $this->get('organisation');

        $this->logger->debug('Logging out user with id ' . $this->get('user.id'));
        $this->f3->clear('SESSION');

        // Revert back settings
        $this->set('theme', $theme);
        $this->set('locale', $locale);
        $this->set('organisation', $organisation);
    }

    public function getRole(): string
    {
        return $this->get('user.role') ?: '';
    }

    /**
     * Checks if the user has the specified role.
     *
     * @param mixed $role a string or an array of strings representing the role(s) to check against the user's role
     *
     * @return bool returns true if the user has the specified role, otherwise false
     *
     * @throws \InvalidArgumentException if the provided role is neither a string nor an array
     */
    public function isRole($role): bool
    {
        if (\is_string($role)) {
            return $role === $this->getRole();
        }
        if (\is_array($role)) {
            return \in_array($this->getRole(), $role, true);
        }

        $this->logger->emergency('Cannot test user role on invalid object type', ['type' => \gettype($role)]);

        throw new \InvalidArgumentException('Role must be a string or an array');
    }

    public function getType(): string
    {
        return $this->get('user.type') ?: '';
    }

    /**
     *  Generates a CSRF Token and stores it in the Session, or reuses the current one
     *  while it is still valid.
     *
     *  Reusing the token keeps every form of a page submittable. Minting a new token on
     *  each call would leave only the last rendered form valid.
     */
    public function generateToken(): string
    {
        if ($this->isTokenLive()) {
            return (string) $this->get(self::CSRF_FIELD);
        }

        $token = $this->internalSession->csrf();
        $this->set(self::CSRF_FIELD, $token);
        $this->set('csrf_valid', true);
        $this->set('csrf_expiry', time() + $this->csrfExpiry);

        return $token;
    }

    /** Extend an active form token without changing the value in open tabs. */
    public function keepTokenAlive(): void
    {
        if (!$this->csrfEnabled || $this->isCommandLineRun()) {
            return;
        }

        if (!$this->isTokenLive()) {
            $this->generateToken();

            return;
        }

        $this->set('csrf_expiry', time() + $this->csrfExpiry);
    }

    public function sid(): ?string
    {
        return $this->internalSession->sid();
    }

    public function isCsrfValid(): bool
    {
        return !$this->csrfEnabled || $this->get('csrf_valid');
    }

    /**
     *  Compares the token sent with the request against the one held in the Session.
     *
     *  The token is read from the X-Csrf-Token header first, then from the request
     *  parameters. Fat-Free only maps GET, POST and COOKIE into the hive, so PUT, DELETE
     *  and PATCH requests, along with any request sending a JSON body, must use the header.
     */
    public function validateToken(): bool
    {
        if (!$this->csrfEnabled) {
            return true;
        }

        // Fat-Free normalises header names, so the key is always X-Csrf-Token
        $sent    = (string) ($this->f3->get('HEADERS.' . self::CSRF_HEADER) ?: $this->f3->get('REQUEST.' . self::CSRF_FIELD));
        $isValid = $this->isTokenLive() && hash_equals((string) $this->get(self::CSRF_FIELD), $sent);

        if (!$isValid) {
            $this->logger->critical('Invalid CSRF token', [
                'alias' => $this->f3->get('ALIAS'),
                'verb'  => $this->f3->get('VERB'),
                'ip'    => $this->f3->get('IP'),
            ]);
        }

        $this->set('csrf_valid', $isValid);
        $this->set('form_errors', $isValid ? [] : [self::CSRF_FIELD => 'Invalid CSRF token']);

        return $isValid;
    }

    /**
     *  Tells whether the Session holds a token that has not expired yet.
     */
    protected function isTokenLive(): bool
    {
        return (bool) $this->get(self::CSRF_FIELD) && time() <= (int) $this->get('csrf_expiry');
    }

    /**
     * A command line run has no cookie to come back with. The test suite runs from the command
     * line too, but stands for web requests.
     */
    protected function isCommandLineRun(): bool
    {
        return \PHP_SAPI === 'cli' && !Environment::isTest();
    }

    protected function initializeSession(?SQL $db, $table, $force, $key)
    {
        if ($this->isCommandLineRun()) {
            // A cache without a DSN accepts every write and stores nothing: saving the session of
            // each scheduled run left one more key in the store, with no expiry
            $this->internalSession = new F3Session(null, $key, new \Cache(false));

            return;
        }

        $sessionCallback = function($session) {
            if (($ip = $session->ip()) !== $this->f3->get('IP')) {
                $this->logger->warning('User changed IP: ' . $ip);
            } else {
                $this->logger->warning('User changed browser/device: ' . $this->f3->get('AGENT'));
            }

            return true;
        };

        if ('CACHE' === $table) {
            $this->internalSession = new CacheSession($this->sessionLifetime(), $sessionCallback, $key);
        } else {
            if (null === $db) {
                // Otherwise this null surfaces as a TypeError deep inside Fat-Free.
                throw new \LogicException(\sprintf(
                    'Session table "%s" needs a database connection, but none was registered yet. '
                    . 'Boot::prepareSession() must run after createDatabaseConnection(), and no Helper or '
                    . 'action may be constructed before it, since building one resolves the session.',
                    $table
                ));
            }

            $this->internalSession = new SQLSession($db, $table, $force, $sessionCallback, $key);
        }

        if (!$this->get(self::CSRF_FIELD)) {
            $this->generateToken();
        }
    }

    private function sessionLifetime(): int
    {
        foreach ([$this->f3->get('session.lifetime'), \ini_get('session.gc_maxlifetime')] as $seconds) {
            if (is_numeric($seconds) && (int) $seconds > 0) {
                return (int) $seconds;
            }
        }

        return 3600;
    }

    /**
     * The cache takes its prefix when it is loaded, which can be before the configured SEED is
     * applied: the keys are then not under SEED, so the cache is asked.
     */
    private function cachePrefixes(): array
    {
        $prefix = (string) (new \ReflectionProperty(\Cache::class, 'prefix'))->getValue(\Cache::instance());
        $prefixes = [$prefix];
        // CLI and web hosts can have different seeds. Never scan an unrelated tenant by default.
        foreach ((array) $this->f3->get('session.cleanup_prefixes') as $extra) {
            if (\is_string($extra) && preg_match('/^[a-zA-Z0-9_-]+$/D', $extra)) {
                $prefixes[] = $extra;
            }
        }

        return array_unique($prefixes);
    }

    private function purgeRedisSessions(string $server, int $cutoff): ?int
    {
        if (!extension_loaded('redis')) {
            return null;
        }

        [$host, $port, $database, $password] = explode(':', $server, 4) + [1 => 6379, 2 => 0, 3 => ''];

        try {
            $redis = new \Redis();
            if (!$redis->connect($host, (int) $port, 2)
                || ('' !== $password && !$redis->auth($password))
                || !$redis->select((int) $database)) {
                $this->logger->warning('Session cleanup could not open the configured Redis database');

                return null;
            }

            $redis->setOption(\Redis::OPT_SCAN, \Redis::SCAN_RETRY);
            $removed = 0;
            foreach ($this->cachePrefixes() as $prefix) {
                $pattern = addcslashes($prefix, '\\*?[]') . '.*.@';
                $cursor = null;
                while (false !== ($keys = $redis->scan($cursor, $pattern, 1000))) {
                    if (!$keys) {
                        continue;
                    }
                    $expired = [];
                    foreach (array_combine($keys, $redis->mGet($keys)) as $key => $raw) {
                        if (\is_string($raw) && $this->isExpiredSession($raw, $cutoff)) {
                            $expired[$key] = $raw;
                        }
                    }
                    if ($expired) {
                        // A web request may have refreshed an entry since MGET.
                        $count = $redis->eval(
                            "local n = 0
                            for i, key in ipairs(KEYS) do
                                if redis.call('GET', key) == ARGV[i] then
                                    n = n + redis.call('DEL', key)
                                end
                            end
                            return n",
                            array_merge(array_keys($expired), array_values($expired)),
                            \count($expired)
                        );
                        if (false === $count) {
                            return null;
                        }
                        $removed += $count;
                    }
                }
            }

            return $removed;
        } catch (\RedisException $exception) {
            $this->logger->warning('Session cleanup Redis error', ['error' => $exception->getMessage()]);

            return null;
        } finally {
            if (isset($redis) && $redis->isConnected()) {
                $redis->close();
            }
        }
    }

    private function purgeFolderSessions(string $folder, int $cutoff): int
    {
        $removed = 0;
        foreach ($this->cachePrefixes() as $prefix) {
            $pattern = addcslashes(mb_rtrim($folder, '/') . '/' . $prefix, '\\*?[]') . '.*.@';
            foreach (glob($pattern) ?: [] as $file) {
                $raw = @file_get_contents($file);
                if (\is_string($raw) && $this->isExpiredSession($raw, $cutoff) && @unlink($file)) {
                    ++$removed;
                }
            }
        }

        return $removed;
    }

    private function isExpiredSession(string $raw, int $cutoff): bool
    {
        $payload = 'igbinary' === strtolower((string) $this->f3->get('SERIALIZER'))
            ? @igbinary_unserialize($raw)
            : @unserialize($raw, ['allowed_classes' => false]);
        if (!\is_array($payload) || !\is_array($payload[0] ?? null) || !\is_string($payload[0]['data'] ?? null)) {
            return false;
        }

        $stamp   = $payload[0]['stamp'] ?? null;

        return is_numeric($stamp) && (int) $stamp < $cutoff;
    }
}
