<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Unit;

use Drupal\Core\Cache\ApcuBackend;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\ChainedFastBackend;
use Drupal\Core\Cache\DatabaseBackend;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\Cache\NullBackend;
use Drupal\Core\Cache\PhpBackend;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\cache_lens\Support\ArrayBackend;
use Drupal\Tests\cache_lens\Support\ContribBackends;
use Drupal\Tests\cache_lens\Support\Memcache\MemcacheBackendStub;
use Drupal\Tests\cache_lens\Support\Redis\RedisBackendStub;
use Drupal\cache_lens\Cache\BackendProfile;
use Drupal\memcache\MemcacheBackend;
use Drupal\redis\Cache\PhpRedis;
use Drupal\redis\Cache\Predis;
use Drupal\redis\Cache\Relay;

/**
 * Tests how an operation is turned into a number of round trips.
 *
 * Counting operations answers the wrong question, and this class is where the
 * right one is answered. The cost of a multi operation is a property of the
 * backend and of the operation together, not of either alone: against Predis a
 * getMultiple() of four hundred cache IDs is one pipelined trip, against
 * phpredis it is four hundred and two, and against Relay four hundred. Every
 * expectation below was read from the contrib source, and the two that could
 * not be settled by reading — whether a phpredis MULTI groups its commands on
 * the wire — was settled by measuring. The point of pinning them here is that
 * when a contrib module changes its mind the module's numbers become wrong
 * rather than merely approximate, and a failing test is how that gets noticed.
 *
 * @coversDefaultClass \Drupal\cache_lens\Cache\BackendProfile
 * @group cache_lens
 */
final class BackendProfileTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  public static function setUpBeforeClass(): void {
    parent::setUpBeforeClass();

    // The profile keys on whole class names, so the branches that describe
    // redis and memcache can only be reached by a backend actually carrying
    // one of those names.
    ContribBackends::declareAll();
  }

  /**
   * Backends that live inside the process cost no round trips at all.
   *
   * @covers ::forBackend
   * @covers ::roundTrips
   *
   * @dataProvider providerLocalBackends
   */
  public function testLocalBackendsCostNothing(string $class): void {
    $profile = BackendProfile::forBackend($this->createMock($class));

    $this->assertSame(BackendProfile::LOCAL, $profile->locality);
    $this->assertFalse($profile->estimated);
    $this->assertSame(0, $profile->roundTrips('get', 1));
    $this->assertSame(0, $profile->roundTrips('getMultiple', 400));
    $this->assertSame(0, $profile->roundTrips('setMultiple', 400));
    $this->assertSame(0, $profile->roundTrips('deleteAll', 1));
  }

  /**
   * Provides the backend classes core ships that never leave the process.
   *
   * @return array<string, array{0: class-string}>
   *   Test cases, each a fully qualified backend class name.
   */
  public static function providerLocalBackends(): array {
    return [
      'APCu' => [ApcuBackend::class],
      'compiled PHP' => [PhpBackend::class],
      'memory' => [MemoryBackend::class],
      'null' => [NullBackend::class],
    ];
  }

  /**
   * The database backend is classified as such and never as remote.
   *
   * @covers ::forBackend
   */
  public function testTheDatabaseBackendIsRecognised(): void {
    $profile = BackendProfile::forBackend($this->createMock(DatabaseBackend::class));

    $this->assertSame(BackendProfile::DATABASE, $profile->locality);
    $this->assertFalse($profile->estimated);
  }

  /**
   * The database backend reads in one query and deletes in chunks.
   *
   * The asymmetry is core's, and it is easy to get backwards: getMultiple()
   * builds a single "cid IN ()" statement of any width, while the deletion and
   * invalidation paths chunk at a thousand cache IDs.
   *
   * @covers ::roundTrips
   *
   * @see \Drupal\Core\Cache\DatabaseBackend::getMultiple()
   * @see \Drupal\Core\Cache\DatabaseBackend::doDeleteMultiple()
   *
   * @dataProvider providerDatabaseReadChunks
   */
  public function testTheDatabaseBackendChunksDeletesButNotReads(string $op, int $count, int $expected): void {
    $profile = BackendProfile::forBackend($this->createMock(DatabaseBackend::class));

    $this->assertSame($expected, $profile->roundTrips($op, $count));
  }

  /**
   * Provides read sizes against the number of queries they cost.
   *
   * @return array<string, array{0: string, 1: int, 2: int}>
   *   Test cases, each an operation, a cache ID count and a query count.
   */
  public static function providerDatabaseReadChunks(): array {
    return [
      // A read is one statement however wide it is: getMultiple() builds a
      // single "cid IN ()" query and never chunks. Only deletions do.
      'an empty read still costs a query' => ['getMultiple', 0, 1],
      'a single cache ID' => ['getMultiple', 1, 1],
      'a thousand cache IDs are still one query' => ['getMultiple', 1000, 1],
      'so are ten thousand' => ['getMultiple', 10000, 1],
      'deletes chunk at a thousand' => ['deleteMultiple', 1001, 2],
      'invalidations chunk the same way' => ['invalidateMultiple', 2001, 3],
    ];
  }

  /**
   * The database backend writes in chunks of a hundred items.
   *
   * @covers ::roundTrips
   *
   * @see \Drupal\Core\Cache\DatabaseBackend::MAX_ITEMS_PER_CACHE_SET
   *
   * @dataProvider providerDatabaseWriteChunks
   */
  public function testTheDatabaseBackendChunksWrites(int $count, int $expected): void {
    $profile = BackendProfile::forBackend($this->createMock(DatabaseBackend::class));

    $this->assertSame($expected, $profile->roundTrips('setMultiple', $count));
  }

  /**
   * Provides write sizes against the number of queries they cost.
   *
   * @return array<string, array{0: int, 1: int}>
   *   Test cases, each an item count and the number of queries it costs.
   */
  public static function providerDatabaseWriteChunks(): array {
    return [
      'a single item' => [1, 1],
      'exactly one chunk' => [100, 1],
      'one over a chunk' => [101, 2],
      'two and a half chunks' => [250, 3],
    ];
  }

  /**
   * Single operations against the database cost one query each.
   *
   * @covers ::roundTrips
   */
  public function testSingleDatabaseOperationsCostOneQuery(): void {
    $profile = BackendProfile::forBackend($this->createMock(DatabaseBackend::class));

    $this->assertSame(1, $profile->roundTrips('get', 1));
    $this->assertSame(1, $profile->roundTrips('set', 1));
    $this->assertSame(1, $profile->roundTrips('delete', 1));
    $this->assertSame(1, $profile->roundTrips('invalidateAll', 1));
    $this->assertSame(1, $profile->roundTrips('garbageCollection', 1));
  }

  /**
   * A phpredis MULTI is a transaction, and every command in it is a trip.
   *
   * This is the reading the whole table exists for, and the one that was wrong
   * for long enough to matter. The redis module groups its reads and its writes
   * with the client's multi() call, which looks like a pipeline and is not one:
   * phpredis writes each queued command to the socket on its own and waits for
   * +QUEUED, so the transaction costs a trip per command plus MULTI and EXEC.
   * Measured against a local Redis with 2000 keys, a MULTI took 25.2 ms where a
   * real PIPELINE took 1.3 ms and 2000 separate calls took 31.7 ms.
   *
   * Reading it as one trip understated a busy page by more than half, and it
   * did so worst on the deployment this module exists for, where a trip crosses
   * an availability zone.
   *
   * @covers ::forBackend
   * @covers ::roundTrips
   *
   * @see \Drupal\redis\Cache\PhpRedis::getMultiple()
   * @see \Drupal\redis\Cache\PhpRedis::set()
   */
  public function testPhpRedisPaysOneTripPerCommandInsideItsTransaction(): void {
    $profile = BackendProfile::forBackend($this->backendNamed(PhpRedis::class));

    $this->assertSame(BackendProfile::REMOTE, $profile->locality);
    $this->assertSame('Redis (phpredis)', $profile->label);
    $this->assertFalse($profile->estimated);

    // 400 hgetall, plus the MULTI and the EXEC around them.
    $this->assertSame(402, $profile->roundTrips('getMultiple', 400));
    // The backend skips the transaction entirely for a single key.
    $this->assertSame(1, $profile->roundTrips('getMultiple', 1));
    $this->assertSame(1, $profile->roundTrips('get', 1));
    // MULTI, HMSET, EXPIRE, EXEC for every entry written.
    $this->assertSame(4, $profile->roundTrips('set', 1));
    $this->assertSame(1600, $profile->roundTrips('setMultiple', 400));
    // A single DEL carries every key.
    $this->assertSame(1, $profile->roundTrips('deleteMultiple', 400));
    // Redis expires entries itself; the call never reaches the server.
    $this->assertSame(0, $profile->roundTrips('garbageCollection', 1));
  }

  /**
   * Every redis client pays one extra trip on its first productive read.
   *
   * The backend checks whether an entry predates the last time the bin was
   * emptied, and that check fetches a stamp from the server the first time it
   * is asked. It is one trip per bin per request, it was missing from the
   * table, and it was the whole of what the verification block used to report
   * as unexplained: on a measured page, eight unaccounted commands and exactly
   * eight bins that had returned data. With it counted, the same page
   * reconciles to zero.
   *
   * @covers ::forBackend
   *
   * @see \Drupal\redis\Cache\CacheBase::getLastDeleteAll()
   *
   * @dataProvider providerRedisBackends
   */
  public function testRedisBackendsChargeTheirFirstRead(string $class): void {
    $this->assertTrue(
      BackendProfile::forBackend($this->backendNamed($class))->chargesFirstRead,
    );
  }

  /**
   * Provides the redis backed clients, which all share that behaviour.
   *
   * @return array<string, array{0: class-string}>
   *   Test cases, each a backend class.
   */
  public static function providerRedisBackends(): array {
    return [
      'phpredis' => [PhpRedis::class],
      'Predis' => [Predis::class],
      'Relay' => [Relay::class],
    ];
  }

  /**
   * Backends that do not read such a stamp are not charged for one.
   *
   * @covers ::forBackend
   */
  public function testOtherBackendsChargeNoFirstRead(): void {
    $this->assertFalse(
      BackendProfile::forBackend($this->backendNamed(MemcacheBackend::class))->chargesFirstRead,
    );
    $this->assertFalse(
      BackendProfile::forBackend($this->createMock(DatabaseBackend::class))->chargesFirstRead,
    );
    $this->assertFalse(
      BackendProfile::forBackend($this->createMock(ApcuBackend::class))->chargesFirstRead,
    );
  }

  /**
   * Predis is the one client that really pipelines.
   *
   * The three redis clients are not interchangeable for this purpose, and the
   * difference runs the opposite way to the one the configuration audit warns
   * about: Predis costs more userland CPU per command and fewer round trips,
   * because it is the only one of the three whose backend uses a genuine
   * pipeline for reads and for writes.
   *
   * @covers ::forBackend
   * @covers ::roundTrips
   *
   * @see \Drupal\redis\Cache\Predis::getMultiple()
   * @see \Drupal\redis\Cache\Predis::set()
   */
  public function testPredisGroupsReadsAndWritesIntoOneTrip(): void {
    $profile = BackendProfile::forBackend($this->backendNamed(Predis::class));

    $this->assertSame(BackendProfile::REMOTE, $profile->locality);
    $this->assertFalse($profile->estimated);
    $this->assertSame(1, $profile->roundTrips('getMultiple', 400));
    $this->assertSame(1, $profile->roundTrips('set', 1));
    // setMultiple is still a loop, but each iteration is one pipelined trip.
    $this->assertSame(400, $profile->roundTrips('setMultiple', 400));
  }

  /**
   * Relay has no pipeline, so even reading is one trip per key.
   *
   * The three redis clients are not interchangeable for this purpose: Relay's
   * getMultiple() is a plain foreach of hgetall. Treating all of "redis" alike
   * would understate a Relay site's read traffic by the size of every multiple
   * read it performs.
   *
   * @covers ::forBackend
   * @covers ::roundTrips
   *
   * @see \Drupal\redis\Cache\Relay::getMultiple()
   */
  public function testRelayReadsOneRoundTripPerKey(): void {
    $profile = BackendProfile::forBackend($this->backendNamed(Relay::class));

    $this->assertSame(BackendProfile::REMOTE, $profile->locality);
    $this->assertFalse($profile->estimated);
    $this->assertSame(40, $profile->roundTrips('getMultiple', 40));
    // Relay writes through the same phpredis style transaction as PhpRedis.
    $this->assertSame(160, $profile->roundTrips('setMultiple', 40));
  }

  /**
   * Every verified backend is costed operation by operation.
   *
   * @covers ::forBackend
   * @covers ::roundTrips
   *
   * @dataProvider providerVerifiedBackendOperations
   */
  public function testVerifiedBackendsAreCostedPerOperation(string $class, string $op, int $count, int $expected): void {
    $profile = BackendProfile::forBackend($this->backendNamed($class));

    $this->assertSame($expected, $profile->roundTrips($op, $count));
  }

  /**
   * Provides each verified backend against the cost of each multi operation.
   *
   * @return array<string, array{0: class-string, 1: string, 2: int, 3: int}>
   *   Test cases, each a backend class, an operation, a cache ID count and the
   *   number of round trips that operation really costs.
   */
  public static function providerVerifiedBackendOperations(): array {
    $cases = [];

    // Every redis client deletes in a single DEL, invalidates one key at a
    // time, and costs one trip for a single-key read. They part company on
    // whether their grouping is a transaction or a pipeline.
    foreach (['phpredis' => PhpRedis::class, 'Predis' => Predis::class, 'Relay' => Relay::class] as $name => $class) {
      $cases[$name . ' batches deletes'] = [$class, 'deleteMultiple', 250, 1];
      $cases[$name . ' invalidates one at a time'] = [$class, 'invalidateMultiple', 250, 250];
      $cases[$name . ' still costs a trip for a single key'] = [$class, 'get', 1, 1];
    }

    // The phpredis client queues inside a MULTI, which costs a trip per key
    // plus one each for the MULTI and the EXEC around them.
    $cases['phpredis reads key by key inside its transaction'] = [PhpRedis::class, 'getMultiple', 250, 252];
    $cases['phpredis writes four trips per entry'] = [PhpRedis::class, 'setMultiple', 250, 1000];

    // Predis is the only client of the three with a real pipeline.
    $cases['Predis batches reads'] = [Predis::class, 'getMultiple', 250, 1];
    $cases['Predis writes one pipelined trip per entry'] = [Predis::class, 'setMultiple', 250, 250];

    $cases['Relay reads one at a time'] = [Relay::class, 'getMultiple', 250, 250];
    $cases['Relay writes four trips per entry'] = [Relay::class, 'setMultiple', 250, 1000];

    $cases['Memcache batches reads'] = [MemcacheBackend::class, 'getMultiple', 250, 1];
    $cases['Memcache writes one at a time'] = [MemcacheBackend::class, 'setMultiple', 250, 250];
    $cases['Memcache deletes one at a time'] = [MemcacheBackend::class, 'deleteMultiple', 250, 250];
    $cases['Memcache invalidates one at a time'] = [MemcacheBackend::class, 'invalidateMultiple', 250, 250];

    return $cases;
  }

  /**
   * A verified backend is named after the client it really uses.
   *
   * @covers ::labelForClass
   *
   * @dataProvider providerBackendLabels
   */
  public function testBackendsAreNamedAfterTheirClient(string $class, string $expected): void {
    $this->assertSame($expected, BackendProfile::labelForClass($class));
  }

  /**
   * Provides backend class names against the name shown for them.
   *
   * @return array<string, array{0: string, 1: string}>
   *   Test cases, each a class name and its display name.
   */
  public static function providerBackendLabels(): array {
    return [
      'phpredis' => [PhpRedis::class, 'Redis (phpredis)'],
      'Predis' => [Predis::class, 'Redis (Predis)'],
      'Relay' => [Relay::class, 'Redis (Relay)'],
      'Memcache' => [MemcacheBackend::class, 'Memcache'],
      'an unrecognised backend falls back to its short name' => ['Drupal\somewhere\Cache\FancyBackend', 'FancyBackend'],
      'a class with no namespace' => ['FancyBackend', 'FancyBackend'],
      'no class at all' => ['', ''],
    ];
  }

  /**
   * An unrecognised backend is read pessimistically and flagged as a guess.
   *
   * Assuming a backend batches when it does not would hide the very problem the
   * report exists to find, so the unknown case is costed as if every cache ID
   * were a separate trip and marked so the report never presents it as fact.
   *
   * @covers ::forBackend
   * @covers ::roundTrips
   */
  public function testAnUnknownBackendIsEstimatedPessimistically(): void {
    $profile = BackendProfile::forBackend(new ArrayBackend());

    $this->assertSame(BackendProfile::UNKNOWN, $profile->locality);
    $this->assertTrue($profile->estimated);
    $this->assertSame(ArrayBackend::class, $profile->backendClass);
    $this->assertSame(1, $profile->roundTrips('get', 1));
    $this->assertSame(40, $profile->roundTrips('getMultiple', 40));
    $this->assertSame(400, $profile->roundTrips('setMultiple', 400));
    $this->assertSame(1, $profile->roundTrips('deleteAll', 0));
  }

  /**
   * A suggestive namespace is not evidence of anything.
   *
   * Recognising backends by the namespace they live in was the original
   * mistake: it accepts any class anybody puts in a namespace of that name and,
   * worse, answers a question the namespace cannot possibly answer, since two
   * classes in the very same redis namespace disagree about whether reads
   * pipeline. Both of these are now unknown, which is the honest answer.
   *
   * @covers ::forBackend
   * @covers ::localityForClass
   *
   * @dataProvider providerSuggestiveNamespaces
   */
  public function testNamespacesAreNotEvidenceOfBatching(string $class): void {
    $profile = BackendProfile::forBackend(new $class());

    $this->assertSame(BackendProfile::UNKNOWN, $profile->locality);
    $this->assertTrue($profile->estimated);
    $this->assertSame(BackendProfile::UNKNOWN, BackendProfile::localityForClass($class));
    $this->assertSame(400, $profile->roundTrips('getMultiple', 400));
  }

  /**
   * Provides backends whose namespace names a cache server they are not.
   *
   * @return array<string, array{0: class-string}>
   *   Test cases, each a backend class in a suggestive namespace.
   */
  public static function providerSuggestiveNamespaces(): array {
    return [
      'a Redis namespace' => [RedisBackendStub::class],
      'a Memcache namespace' => [MemcacheBackendStub::class],
    ];
  }

  /**
   * A mock of the bare interface is unknown, not accidentally recognised.
   *
   * @covers ::forBackend
   */
  public function testAnAnonymousBackendIsUnknown(): void {
    $profile = BackendProfile::forBackend($this->createMock(CacheBackendInterface::class));

    $this->assertSame(BackendProfile::UNKNOWN, $profile->locality);
    $this->assertTrue($profile->estimated);
  }

  /**
   * The chain wrapper contributes nothing of its own.
   *
   * Its two tiers are instrumented separately, so charging the wrapper as well
   * would count every operation of every chained bin twice.
   *
   * @covers ::chained
   * @covers ::roundTrips
   */
  public function testTheChainedProfileContributesNoRoundTrips(): void {
    $profile = BackendProfile::chained(ChainedFastBackend::class);

    $this->assertSame(BackendProfile::CHAIN, $profile->locality);
    $this->assertSame(ChainedFastBackend::class, $profile->backendClass);
    $this->assertSame('Two tiers', $profile->label);
    $this->assertFalse($profile->estimated);
    $this->assertSame(0, $profile->roundTrips('get', 1));
    $this->assertSame(0, $profile->roundTrips('getMultiple', 400));
    $this->assertSame(0, $profile->roundTrips('setMultiple', 400));
  }

  /**
   * The class of the wrapped backend is kept for display.
   *
   * @covers ::forBackend
   */
  public function testTheBackendClassIsRemembered(): void {
    $backend = $this->createMock(NullBackend::class);

    $this->assertSame($backend::class, BackendProfile::forBackend($backend)->backendClass);
  }

  /**
   * A backend can be classified from its name without being built.
   *
   * The tiers of a chained bin are described by name on purpose: instantiating
   * a second copy of a remote backend purely to ask where it lives would open
   * another connection, which is a strange price to pay for a label.
   *
   * @covers ::localityForClass
   *
   * @dataProvider providerClassNames
   */
  public function testClassNamesAreClassifiedWithoutInstantiation(string $class, string $expected): void {
    $this->assertSame($expected, BackendProfile::localityForClass($class));
  }

  /**
   * Provides backend class names against the locality they imply.
   *
   * @return array<string, array{0: string, 1: string}>
   *   Test cases, each a class name and a locality constant.
   */
  public static function providerClassNames(): array {
    return [
      'APCu' => [ApcuBackend::class, BackendProfile::LOCAL],
      'compiled PHP' => [PhpBackend::class, BackendProfile::LOCAL],
      'memory' => [MemoryBackend::class, BackendProfile::LOCAL],
      'null' => [NullBackend::class, BackendProfile::LOCAL],
      'the database' => [DatabaseBackend::class, BackendProfile::DATABASE],
      'phpredis' => [PhpRedis::class, BackendProfile::REMOTE],
      'Predis' => [Predis::class, BackendProfile::REMOTE],
      'Relay' => [Relay::class, BackendProfile::REMOTE],
      'Memcache' => [MemcacheBackend::class, BackendProfile::REMOTE],
      'something nobody knows' => [ArrayBackend::class, BackendProfile::UNKNOWN],
      'a class that does not exist' => ['Drupal\nowhere\Backend', BackendProfile::UNKNOWN],
      'no class at all' => ['', BackendProfile::UNKNOWN],
    ];
  }

  /**
   * Produces a backend of a given class without constructing it.
   *
   * When the contributed module really is installed, its backend cannot be
   * built without a live client and a checksum provider, and building one would
   * mean opening a connection to a cache server to ask a question about a class
   * name. The profile reads nothing but the class, so an uninitialised instance
   * of the real class is both sufficient and closer to production than a stub.
   *
   * @param string $class
   *   The backend class to present.
   *
   * @return \Drupal\Core\Cache\CacheBackendInterface
   *   An instance of that exact class.
   */
  private function backendNamed(string $class): CacheBackendInterface {
    $backend = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    $this->assertInstanceOf(CacheBackendInterface::class, $backend);

    return $backend;
  }

}
