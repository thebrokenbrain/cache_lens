<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Cache;

use Drupal\Core\Cache\ApcuBackend;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\DatabaseBackend;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\Cache\NullBackend;
use Drupal\Core\Cache\PhpBackend;

/**
 * Describes where a cache backend lives and how each operation behaves.
 *
 * Counting operations answers the wrong question. What a remote cache bills
 * for is the number of times the process had to leave, and that is not a
 * property of the operation alone: it depends on the backend, and on the
 * backend it depends on the operation.
 *
 * Assuming that "a multi operation is one trip" is wrong in both directions
 * and by large factors. Every entry in the table below was read from the
 * contrib source rather than inferred: the redis module writes with a loop of
 * single sets, so a setMultiple of a hundred items is a hundred trips; its
 * Relay client has no pipeline at all, so even reads are one trip per key.
 * Guessing from a namespace would have reported both as one.
 *
 * The subtlest of those readings is the one that used to be wrong here. Both
 * the phpredis and the Relay backend group their commands with the client's
 * multi() call, which reads like a pipeline and is not one. A phpredis MULTI
 * opens a transaction: every queued command is written to the socket on its
 * own and waits for the server to answer +QUEUED, so N commands inside a MULTI
 * cost N round trips plus one each for MULTI and EXEC. Only multi(PIPELINE),
 * which the redis module never uses, sends them together. Measured against a
 * local Redis with 2000 keys: 2000 separate hGetAll took 31.7 ms, the same
 * calls inside a MULTI took 25.2 ms, and a real PIPELINE took 1.3 ms. Reading
 * the transaction as a single trip understated a page's real cost by more than
 * a factor of two, and it understated it worst on exactly the deployment this
 * module exists for, where every trip crosses an availability zone.
 *
 * A backend that is not in the table is counted pessimistically and flagged as
 * an estimate, so a figure the module cannot vouch for is never presented as
 * though it could.
 */
final class BackendProfile {

  /**
   * Backend lives in this process: shared memory, static arrays, opcache.
   */
  public const LOCAL = 'local';

  /**
   * Backend lives behind the network: Redis, Memcache.
   */
  public const REMOTE = 'remote';

  /**
   * Backend lives in the site database.
   */
  public const DATABASE = 'db';

  /**
   * Backend could not be classified.
   */
  public const UNKNOWN = 'unknown';

  /**
   * Backend is a chained wrapper whose tiers are instrumented separately.
   *
   * Its own operations cost no round trips of their own: the real traffic is
   * attributed to the L1 and L2 backends underneath, and counting it twice
   * would inflate every total in the report.
   */
  public const CHAIN = 'chain';

  /**
   * Round trips an operation costs, as a cost per key plus a fixed cost.
   *
   * An operation is described by three numbers, which is the least that can
   * express what the real backends do:
   * - per_key: trips paid once per cache ID the operation carries.
   * - fixed: trips paid once for the operation itself, such as the MULTI and
   *   the EXEC that wrap a phpredis transaction.
   * - single_key: the total when the operation carries one key, for backends
   *   that skip the wrapper in that case. Absent when there is no such
   *   shortcut.
   *
   * A batched operation is per_key 0 and fixed 1; a per-key one is per_key 1
   * and fixed 0. Both remain expressible, so nothing that was right before
   * became harder to say.
   */
  private const COST_PER_KEY = 'per_key';
  private const COST_FIXED = 'fixed';
  private const COST_SINGLE_KEY = 'single_key';

  /**
   * The cost shape of an operation that costs one trip whatever it carries.
   */
  private const BATCHED = [self::COST_PER_KEY => 0, self::COST_FIXED => 1];

  /**
   * The cost shape of an operation that costs one trip per key.
   */
  private const PER_ITEM = [self::COST_PER_KEY => 1, self::COST_FIXED => 0];

  /**
   * The cost shape of an operation that never leaves the process.
   */
  private const FREE = [self::COST_PER_KEY => 0, self::COST_FIXED => 0];

  /**
   * The cost shape of a read inside a phpredis style MULTI.
   *
   * One trip per key, plus MULTI and EXEC. Both backends that use it skip the
   * transaction entirely when a single key is asked for.
   *
   * @see \Drupal\redis\Cache\PhpRedis::getMultiple()
   */
  private const TRANSACTIONAL_READ = [
    self::COST_PER_KEY => 1,
    self::COST_FIXED => 2,
    self::COST_SINGLE_KEY => 1,
  ];

  /**
   * The cost shape of a write inside a phpredis style MULTI.
   *
   * Every entry is written as MULTI, HMSET, EXPIRE, EXEC, and none of those
   * four is pipelined, so one cache entry costs four trips.
   *
   * @see \Drupal\redis\Cache\PhpRedis::set()
   */
  private const TRANSACTIONAL_WRITE = [self::COST_PER_KEY => 4, self::COST_FIXED => 0];

  /**
   * Cache IDs deleted or invalidated per query by the database backend.
   *
   * @see \Drupal\Core\Cache\DatabaseBackend::doDeleteMultiple()
   * @see \Drupal\Core\Cache\DatabaseBackend::invalidateMultiple()
   */
  private const DB_DELETE_CHUNK = 1000;

  /**
   * Cache IDs written per query by the database backend.
   *
   * @see \Drupal\Core\Cache\DatabaseBackend::MAX_ITEMS_PER_CACHE_SET
   */
  private const DB_WRITE_CHUNK = 100;

  /**
   * Verified behaviour of the remote backends, by class and by operation.
   *
   * Operations absent from a map cost one round trip. Every entry was checked
   * against the module source for the version named in the comment; when a
   * contrib module changes this, the profile becomes wrong rather than
   * approximate, which is why the module's own tests pin these values.
   *
   * "first_read" marks a backend that pays one extra trip the first time a
   * read in the request brings anything back. The redis backends all do:
   * expandEntry() calls getLastDeleteAll(), which issues a GET the first time
   * it is asked and then memoises the answer on the instance. It is one trip
   * per Redis-backed bin per request, it was missing from this table, and it
   * accounted for the whole of the residue the module used to describe as
   * unavoidable noise — on a measured page, eight unexplained commands and
   * exactly eight bins that had returned data.
   *
   * @see \Drupal\redis\Cache\CacheBase::getLastDeleteAll()
   */
  private const REMOTE_BACKENDS = [
    // Redis module 8.x-1.11, src/Cache/PhpRedis.php and CacheBase.php.
    // getMultiple wraps one hgetall per key in a MULTI, which is a transaction
    // rather than a pipeline; set wraps HMSET and EXPIRE in the same kind of
    // transaction; setMultiple is a loop of set; deleteMultiple is a single DEL
    // carrying every key; invalidateMultiple is a loop of hGet, each followed
    // by an hSet only when the entry was still valid, so its real cost is
    // between one and two trips per key and the lower bound is counted.
    'Drupal\redis\Cache\PhpRedis' => [
      'first_read' => TRUE,
      'label' => 'Redis (phpredis)',
      'ops' => [
        'getMultiple' => self::TRANSACTIONAL_READ,
        'set' => self::TRANSACTIONAL_WRITE,
        'setMultiple' => self::TRANSACTIONAL_WRITE,
        'deleteMultiple' => self::BATCHED,
        'invalidateMultiple' => self::PER_ITEM,
        // CacheBase::garbageCollection() has an empty body: Redis expires
        // entries itself, so the call never reaches the server.
        'garbageCollection' => self::FREE,
      ],
    ],
    // Redis module 8.x-1.11, src/Cache/Predis.php. Predis is the one client of
    // the three with a genuine pipeline, and the backend uses it for both
    // getMultiple and set, so a read of any width and a write of one entry are
    // each a single trip. It pays for that in userland CPU, which is the
    // trade the configuration audit describes.
    'Drupal\redis\Cache\Predis' => [
      'first_read' => TRUE,
      'label' => 'Redis (Predis)',
      'ops' => [
        'getMultiple' => self::BATCHED,
        'set' => self::BATCHED,
        'setMultiple' => self::PER_ITEM,
        'deleteMultiple' => self::BATCHED,
        'invalidateMultiple' => self::PER_ITEM,
        'garbageCollection' => self::FREE,
      ],
    ],
    // Redis module 8.x-1.11, src/Cache/Relay.php:63-77 and 131-139. Reads are
    // a plain foreach of hgetall with no grouping at all. Writes go through
    // multi(), and the Relay extension implements phpredis' client interface,
    // so the transaction behaves the same way and costs the same four trips.
    // Relay also keeps its own in-process copy of some bins, which can spare
    // trips this table cannot see, so its read figure is an upper bound.
    'Drupal\redis\Cache\Relay' => [
      'first_read' => TRUE,
      'label' => 'Redis (Relay)',
      'ops' => [
        'getMultiple' => self::PER_ITEM,
        'set' => self::TRANSACTIONAL_WRITE,
        'setMultiple' => self::TRANSACTIONAL_WRITE,
        'deleteMultiple' => self::BATCHED,
        'invalidateMultiple' => self::PER_ITEM,
        'garbageCollection' => self::FREE,
      ],
    ],
    // Memcache module 8.x-2.5, src/MemcacheBackend.php: getMulti batches, and
    // every other multi operation is a loop. The protocol has no transaction
    // to misread, so a write is the single command it looks like.
    'Drupal\memcache\MemcacheBackend' => [
      'label' => 'Memcache',
      'ops' => [
        'getMultiple' => self::BATCHED,
        'deleteMultiple' => self::PER_ITEM,
        'setMultiple' => self::PER_ITEM,
        'invalidateMultiple' => self::PER_ITEM,
      ],
    ],
  ];

  /**
   * Constructs a BackendProfile.
   *
   * @param string $locality
   *   One of the locality constants.
   * @param string $backendClass
   *   The concrete backend class, for display.
   * @param string $label
   *   A human readable name for the backend.
   * @param array $ops
   *   Operation name to batching behaviour.
   * @param bool $estimated
   *   Whether the round trip count is a pessimistic guess rather than a
   *   behaviour the module has verified.
   * @param bool $chargesFirstRead
   *   Whether the backend pays one extra trip the first time a read in the
   *   request comes back with anything.
   */
  private function __construct(
    public readonly string $locality,
    public readonly string $backendClass,
    public readonly string $label,
    private readonly array $ops,
    public readonly bool $estimated,
    public readonly bool $chargesFirstRead = FALSE,
  ) {}

  /**
   * Builds the profile of a chained backend whose tiers are instrumented.
   *
   * @param string $backendClass
   *   The chained backend class, for display.
   *
   * @return self
   *   A profile that contributes no round trips of its own.
   */
  public static function chained(string $backendClass): self {
    return new self(self::CHAIN, $backendClass, 'Two tiers', [], FALSE);
  }

  /**
   * Builds the profile of a concrete backend.
   *
   * @param \Drupal\Core\Cache\CacheBackendInterface $backend
   *   The backend to classify.
   *
   * @return self
   *   The matching profile.
   */
  public static function forBackend(CacheBackendInterface $backend): self {
    $class = $backend::class;

    if ($backend instanceof ApcuBackend) {
      return new self(self::LOCAL, $class, 'APCu (this process)', [], FALSE);
    }
    if ($backend instanceof PhpBackend) {
      return new self(self::LOCAL, $class, 'PHP files (opcache)', [], FALSE);
    }
    if ($backend instanceof MemoryBackend) {
      return new self(self::LOCAL, $class, 'Memory (this request)', [], FALSE);
    }
    if ($backend instanceof NullBackend) {
      return new self(self::LOCAL, $class, 'Disabled', [], FALSE);
    }
    if ($backend instanceof DatabaseBackend) {
      return new self(self::DATABASE, $class, 'Site database', [], FALSE);
    }

    if (isset(self::REMOTE_BACKENDS[$class])) {
      $known = self::REMOTE_BACKENDS[$class];
      return new self(
        self::REMOTE,
        $class,
        $known['label'],
        $known['ops'],
        FALSE,
        $known['first_read'] ?? FALSE,
      );
    }

    // Everything else is assumed to be remote and to batch nothing, which is
    // the worst case, and is flagged so the report never presents the number
    // as though it were measured.
    return new self(self::UNKNOWN, $class, self::shortName($class), [], TRUE);
  }

  /**
   * Counts how many round trips an operation costs.
   *
   * @param string $op
   *   The operation name.
   * @param int $count
   *   How many cache IDs or items were involved.
   *
   * @return int
   *   The number of times the process left, zero for local backends.
   */
  public function roundTrips(string $op, int $count): int {
    if ($this->locality === self::LOCAL || $this->locality === self::CHAIN) {
      return 0;
    }

    if ($this->locality === self::DATABASE) {
      return match ($op) {
        // Reads are one statement whatever their width: getMultiple() builds a
        // single IN () query and never chunks. Only deletes and invalidations
        // are chunked, and writes use a smaller chunk of their own.
        'deleteMultiple', 'invalidateMultiple' => max(1, (int) ceil($count / self::DB_DELETE_CHUNK)),
        'setMultiple' => max(1, (int) ceil($count / self::DB_WRITE_CHUNK)),
        default => 1,
      };
    }

    $shape = $this->ops[$op] ?? NULL;
    if ($shape === NULL) {
      // An operation the table says nothing about, or an unknown backend where
      // the pessimistic reading is one trip per key.
      return $this->estimated ? max(1, $count) : 1;
    }

    // An operation always carries at least the one key it was called with,
    // even when the caller passed an empty array and the count came back zero.
    $keys = max(1, $count);

    if ($keys === 1 && isset($shape[self::COST_SINGLE_KEY])) {
      return $shape[self::COST_SINGLE_KEY];
    }

    return $shape[self::COST_PER_KEY] * $keys + $shape[self::COST_FIXED];
  }

  /**
   * Shortens a fully qualified class name for display.
   *
   * @param string $class
   *   The class name.
   *
   * @return string
   *   The last segment.
   */
  private static function shortName(string $class): string {
    $position = strrpos($class, '\\');
    return $position === FALSE ? $class : substr($class, $position + 1);
  }

  /**
   * Classifies a backend from its class name alone.
   *
   * Used where only the name is at hand, such as describing the tiers of a
   * chained bin: building a second instance of a backend purely to classify it
   * would open another connection.
   *
   * @param string $class
   *   The backend class name.
   *
   * @return string
   *   One of the locality constants.
   */
  public static function localityForClass(string $class): string {
    if ($class === '') {
      return self::UNKNOWN;
    }

    if (is_a($class, ApcuBackend::class, TRUE)
      || is_a($class, PhpBackend::class, TRUE)
      || is_a($class, MemoryBackend::class, TRUE)
      || is_a($class, NullBackend::class, TRUE)) {
      return self::LOCAL;
    }

    if (is_a($class, DatabaseBackend::class, TRUE)) {
      return self::DATABASE;
    }

    if (isset(self::REMOTE_BACKENDS[$class])) {
      return self::REMOTE;
    }

    return self::UNKNOWN;
  }

  /**
   * Classifies a cache tag checksum provider by class name.
   *
   * The provider is not a cache backend and never appears in the table above,
   * but its lookups are real round trips and have to be attributed somewhere.
   *
   * @param string $class
   *   The checksum provider class name.
   *
   * @return string
   *   One of the locality constants.
   */
  public static function localityForChecksumClass(string $class): string {
    if ($class === '') {
      return self::UNKNOWN;
    }

    if (str_contains($class, 'DatabaseCacheTagsChecksum')) {
      return self::DATABASE;
    }

    $lower = strtolower($class);
    if (str_contains($lower, '\\redis\\') || str_contains($lower, '\\memcache\\')) {
      return self::REMOTE;
    }

    return self::UNKNOWN;
  }

  /**
   * Names a backend class for display without instantiating it.
   *
   * @param string $class
   *   The backend class name.
   *
   * @return string
   *   A human readable name.
   */
  public static function labelForClass(string $class): string {
    return self::REMOTE_BACKENDS[$class]['label'] ?? self::shortName($class);
  }

}
