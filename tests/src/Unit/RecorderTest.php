<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\cache_lens\Recorder\Recorder;

/**
 * Tests the request buffer.
 *
 * The recorder is called on every cache operation of a sampled request, so it
 * carries two obligations that pull against each other: keep everything the
 * report needs, and never let a pathological request turn the buffer into the
 * memory problem. Both the cap and the failure circuit breaker exist for the
 * second obligation, and both are tested here as behaviour rather than as
 * configuration.
 *
 * @coversDefaultClass \Drupal\cache_lens\Recorder\Recorder
 * @group cache_lens
 */
final class RecorderTest extends UnitTestCase {

  /**
   * Operations are kept in the order they happened.
   *
   * @covers ::recordOperation
   * @covers ::drain
   */
  public function testOperationsAreBuffered(): void {
    $recorder = new Recorder();

    $recorder->recordOperation('render', 'get', '', 'db', 1, 1, 1, 1000, 'cid-one');
    $recorder->recordOperation('render', 'set', '', 'db', 1, 0, 1, 2000, 'cid-two');
    $recorder->recordOperation('config', 'getMultiple', 'l2', 'remote', 5, 3, 1, 3000, 'cid-three', 2);

    $raw = $recorder->drain();

    $this->assertCount(3, $raw['ops']);
    $this->assertFalse($raw['truncated']);
    $this->assertSame(0, $raw['failures']);

    $third = $raw['ops'][2];
    $this->assertSame('config', $third[Recorder::OP_BIN]);
    $this->assertSame('getMultiple', $third[Recorder::OP_NAME]);
    $this->assertSame('l2', $third[Recorder::OP_TIER]);
    $this->assertSame('remote', $third[Recorder::OP_LOCALITY]);
    $this->assertSame(5, $third[Recorder::OP_REQUESTED]);
    $this->assertSame(3, $third[Recorder::OP_HITS]);
    $this->assertSame(1, $third[Recorder::OP_ROUND_TRIPS]);
    $this->assertSame(3000, $third[Recorder::OP_DURATION]);
    $this->assertSame('cid-three', $third[Recorder::OP_CID]);
    $this->assertSame(2, $third[Recorder::OP_REDIRECTS]);
    $this->assertSame(-1, $third[Recorder::OP_LOOKUP]);
  }

  /**
   * A cache ID long enough to be a memory problem is cut down to size.
   *
   * @covers ::recordOperation
   */
  public function testLongCacheIdsAreTruncated(): void {
    $recorder = new Recorder();
    $recorder->recordOperation('render', 'get', '', 'db', 1, 1, 1, 0, str_repeat('a', 900));

    $raw = $recorder->drain();

    $this->assertSame(512, strlen($raw['ops'][0][Recorder::OP_CID]));
  }

  /**
   * The cap stops collection and says so, rather than silently losing data.
   *
   * @covers ::recordOperation
   * @covers ::isCollecting
   */
  public function testTheCapTruncatesAndFlagsTheSample(): void {
    $recorder = new Recorder(3);

    for ($i = 0; $i < 10; $i++) {
      $recorder->recordOperation('render', 'get', '', 'db', 1, 1, 1, 0, 'cid-' . $i);
    }

    $raw = $recorder->drain();

    $this->assertCount(3, $raw['ops']);
    $this->assertTrue($raw['truncated']);
    $this->assertFalse($recorder->isCollecting());
    $this->assertSame('cid-2', $raw['ops'][2][Recorder::OP_CID]);
  }

  /**
   * Operations performed inside a lookup are attributed to it.
   *
   * @covers ::openLookup
   * @covers ::closeLookup
   * @covers ::recordOperation
   */
  public function testOperationsAreAttributedToTheOpenLookup(): void {
    $recorder = new Recorder();

    $recorder->recordOperation('render', 'get', '', 'db', 1, 0, 1, 0, 'before');

    $first = $recorder->openLookup('render', ['block', 'system_branding'], ['theme'], 'get');
    $recorder->recordOperation('render', 'get', '', 'db', 1, 1, 1, 0, 'inside-first');
    $recorder->closeLookup($first, TRUE, 5000);

    $second = $recorder->openLookup('render', ['block', 'system_menu'], ['user.permissions'], 'get');
    $recorder->recordOperation('render', 'get', '', 'db', 1, 0, 1, 0, 'inside-second');
    $recorder->closeLookup($second, FALSE, 7000);

    $recorder->recordOperation('render', 'get', '', 'db', 1, 0, 1, 0, 'after');

    $raw = $recorder->drain();

    $this->assertSame(0, $first);
    $this->assertSame(1, $second);
    $this->assertSame(
      [-1, 0, 1, -1],
      array_column($raw['ops'], Recorder::OP_LOOKUP),
    );

    $this->assertCount(2, $raw['lookups']);
    $this->assertSame('render', $raw['lookups'][0][Recorder::LOOKUP_BIN]);
    $this->assertSame('block:system_branding', $raw['lookups'][0][Recorder::LOOKUP_KEYS]);
    $this->assertSame(['theme'], $raw['lookups'][0][Recorder::LOOKUP_CONTEXTS]);
    $this->assertSame('get', $raw['lookups'][0][Recorder::LOOKUP_OP]);
    $this->assertTrue($raw['lookups'][0][Recorder::LOOKUP_HIT]);
    $this->assertSame(5000, $raw['lookups'][0][Recorder::LOOKUP_DURATION]);
    $this->assertFalse($raw['lookups'][1][Recorder::LOOKUP_HIT]);
    $this->assertSame(7000, $raw['lookups'][1][Recorder::LOOKUP_DURATION]);
  }

  /**
   * Closing a batch does not close the lookup that surrounds it.
   *
   * @covers ::openLookupBatch
   * @covers ::closeLookup
   */
  public function testBatchesLeaveTheSurroundingLookupOpen(): void {
    $recorder = new Recorder();

    $outer = $recorder->openLookup('render', ['page'], [], 'get');

    // A batch resolves several fragments in one call, and closing it closes
    // its members one after another. The first close takes the whole batch off
    // the stack; the second used to eat whatever was underneath, which is the
    // lookup that was open around it. Everything recorded afterwards was then
    // attributed to nothing.
    $handles = $recorder->openLookupBatch('render', [
      ['keys' => ['block', 'a'], 'contexts' => []],
      ['keys' => ['block', 'b'], 'contexts' => []],
    ], 'get');

    foreach ($handles as $handle) {
      $recorder->closeLookup($handle, TRUE, 1000);
    }

    $recorder->recordOperation('render', 'set', '', 'db', 1, 0, 1, 0, 'after-batch');
    $recorder->closeLookup($outer, FALSE, 9000);

    $raw = $recorder->drain();
    $after = $this->operationNamed($raw, 'after-batch');

    $this->assertSame(
      $outer,
      $after[Recorder::OP_LOOKUP],
      'The operation after the batch was still charged to the surrounding lookup.',
    );
  }

  /**
   * A lookup that has already been closed cannot close anything else.
   *
   * @covers ::closeLookup
   */
  public function testClosingTwiceDisturbsNothing(): void {
    $recorder = new Recorder();

    $outer = $recorder->openLookup('render', ['page'], [], 'get');
    $inner = $recorder->openLookup('render', ['block'], [], 'get');
    $recorder->closeLookup($inner, TRUE, 1000);
    $recorder->closeLookup($inner, TRUE, 1000);

    $recorder->recordOperation('render', 'get', '', 'db', 1, 0, 1, 0, 'after');
    $recorder->closeLookup($outer, FALSE, 2000);

    $raw = $recorder->drain();

    $this->assertSame($outer, $this->operationNamed($raw, 'after')[Recorder::OP_LOOKUP]);
  }

  /**
   * Finds one recorded operation by its cache ID.
   *
   * @param array $raw
   *   The drained buffer.
   * @param string $cid
   *   The cache ID to look for.
   *
   * @return array
   *   The operation.
   */
  private function operationNamed(array $raw, string $cid): array {
    foreach ($raw['ops'] as $operation) {
      if ($operation[Recorder::OP_CID] === $cid) {
        return $operation;
      }
    }

    $this->fail(sprintf('No operation was recorded for "%s".', $cid));
  }

  /**
   * A nested lookup hands attribution back to the one that contains it.
   *
   * Render caching nests by construction: a lookup for a block can trigger the
   * lookup of everything inside it, and attributing the inner trips to the
   * outer element would blame the wrong thing.
   *
   * @covers ::openLookup
   * @covers ::closeLookup
   */
  public function testNestedLookupsRestoreTheirParent(): void {
    $recorder = new Recorder();

    $outer = $recorder->openLookup('render', ['page'], [], 'get');
    $recorder->recordOperation('render', 'get', '', 'db', 1, 0, 1, 0, 'outer-before');

    $inner = $recorder->openLookup('render', ['page', 'block'], [], 'get');
    $recorder->recordOperation('render', 'get', '', 'db', 1, 1, 1, 0, 'inner');
    $recorder->closeLookup($inner, TRUE, 1000);

    $recorder->recordOperation('render', 'set', '', 'db', 1, 0, 1, 0, 'outer-after');
    $recorder->closeLookup($outer, FALSE, 9000);

    $recorder->recordOperation('render', 'get', '', 'db', 1, 0, 1, 0, 'outside');

    $raw = $recorder->drain();

    $this->assertSame(
      [$outer, $inner, $outer, -1],
      array_column($raw['ops'], Recorder::OP_LOOKUP),
    );
  }

  /**
   * Closing the parent of an abandoned lookup cleans the stack up.
   *
   * A lookup whose close never runs would otherwise capture every operation of
   * the rest of the request.
   *
   * @covers ::closeLookup
   */
  public function testClosingParentDiscardsAnAbandonedChild(): void {
    $recorder = new Recorder();

    $outer = $recorder->openLookup('render', ['page'], [], 'get');
    $recorder->openLookup('render', ['page', 'orphan'], [], 'get');
    $recorder->closeLookup($outer, FALSE, 100);

    $recorder->recordOperation('render', 'get', '', 'db', 1, 0, 1, 0, 'after');

    $raw = $recorder->drain();

    $this->assertSame(-1, $raw['ops'][0][Recorder::OP_LOOKUP]);
  }

  /**
   * An unknown handle is ignored rather than corrupting the buffer.
   *
   * @covers ::closeLookup
   */
  public function testClosingAnUnknownHandleIsHarmless(): void {
    $recorder = new Recorder();

    $recorder->closeLookup(-1, TRUE, 100);
    $recorder->closeLookup(42, TRUE, 100);

    $this->assertSame([], $recorder->drain()['lookups']);
  }

  /**
   * Checksum lookups are aggregated rather than listed.
   *
   * @covers ::recordChecksum
   */
  public function testChecksumsAreAggregated(): void {
    $recorder = new Recorder();

    $recorder->recordChecksum(3, 1000, TRUE);
    $recorder->recordChecksum(2, 500, FALSE);
    $recorder->recordChecksum(4, 250, TRUE);

    $this->assertSame(
      ['count' => 3, 'tags' => 9, 'duration' => 1750, 'queries' => 2],
      $recorder->drain()['checksums'],
    );
  }

  /**
   * A systematic instrumentation failure stops collection for good.
   *
   * Swallowing one failure is fail-open. Swallowing the same failure on every
   * operation of the request would be a tax paid for nothing, so the recorder
   * gives up instead.
   *
   * @covers ::recordFailure
   * @covers ::isCollecting
   */
  public function testFailuresPastTheThresholdStopCollection(): void {
    $recorder = new Recorder(5000, 3);

    $recorder->recordOperation('render', 'get', '', 'db', 1, 1, 1, 0, 'kept');

    $recorder->recordFailure();
    $recorder->recordFailure();
    $this->assertTrue($recorder->isCollecting());

    $recorder->recordFailure();
    $this->assertFalse($recorder->isCollecting());

    $recorder->recordOperation('render', 'get', '', 'db', 1, 1, 1, 0, 'dropped');
    $recorder->recordChecksum(1, 100, TRUE);
    $this->assertSame(-1, $recorder->openLookup('render', ['x'], [], 'get'));

    $raw = $recorder->drain();

    $this->assertCount(1, $raw['ops']);
    $this->assertSame('kept', $raw['ops'][0][Recorder::OP_CID]);
    $this->assertSame([], $raw['lookups']);
    $this->assertSame(0, $raw['checksums']['count']);
    $this->assertSame(3, $raw['failures']);
  }

  /**
   * The backend serving each bin and tier is remembered once.
   *
   * A round trip count is meaningless without the backend it was counted
   * against, and the backend never changes within a request, so it is recorded
   * beside the buffer rather than repeated on every operation.
   *
   * @covers ::registerBackend
   * @covers ::drain
   */
  public function testBackendsAreRegisteredPerBinAndTier(): void {
    $recorder = new Recorder();

    $recorder->registerBackend('render', '', 'Drupal\redis\Cache\PhpRedis', 'Redis (phpredis)', 'remote', FALSE);
    $recorder->registerBackend('bootstrap', 'l1', 'Drupal\Core\Cache\ApcuBackend', 'APCu (this process)', 'local', FALSE);
    $recorder->registerBackend('bootstrap', 'l2', 'Drupal\somewhere\Backend', 'Backend', 'unknown', TRUE);

    $backends = $recorder->drain()['backends'];

    $this->assertCount(3, $backends);
    $this->assertSame([
      'bin' => 'bootstrap',
      'tier' => 'l2',
      'class' => 'Drupal\somewhere\Backend',
      'label' => 'Backend',
      'locality' => 'unknown',
      'estimated' => TRUE,
    ], $backends[2]);
  }

  /**
   * A bin wrapped twice is still one backend, not two.
   *
   * The cache factory is consulted many times per request, and every wrapper
   * announces itself, so a list rather than a map would grow with the traffic
   * it is meant to describe.
   *
   * @covers ::registerBackend
   */
  public function testRegisteringTheSameBinTwiceReplacesIt(): void {
    $recorder = new Recorder();

    $recorder->registerBackend('render', '', 'Drupal\Core\Cache\DatabaseBackend', 'Site database', 'db', FALSE);
    $recorder->registerBackend('render', '', 'Drupal\Core\Cache\DatabaseBackend', 'Site database', 'db', FALSE);

    $this->assertCount(1, $recorder->drain()['backends']);
  }

  /**
   * The CPU figure is the CPU of this request, not of the worker's whole life.
   *
   * Under PHP-FPM getrusage() reports the worker process since it started, so a
   * single reading taken at the end of a request reports every request that
   * worker has ever served: a number that grows all day and describes nothing.
   * Only the difference between two readings is a request's own cost, which is
   * why the recorder takes the first one when it is built.
   *
   * @covers ::drain
   */
  public function testCpuTimeIsMeasuredAsDeltaAndNotAsAbsoluteReading(): void {
    if (!\function_exists('getrusage')) {
      $this->markTestSkipped('This assertion needs getrusage().');
    }

    $before = self::processCpuMs();
    $recorder = new Recorder();
    self::burnCpu(60.0);
    $cpu = $recorder->drain()['cpu_ms'];
    $spentAround = self::processCpuMs() - $before;

    $this->assertNotNull($cpu);

    // The burn really cost CPU, so a delta cannot be zero.
    $this->assertGreaterThan(0.0, $cpu);

    // And it cannot exceed what an independent pair of readings taken around
    // the recorder saw, which an absolute reading would exceed by however long
    // the test runner had been running.
    $this->assertLessThanOrEqual($spentAround + 1.0, $cpu);
  }

  /**
   * Draining hands over the buffer and leaves nothing behind.
   *
   * @covers ::drain
   */
  public function testDrainEmptiesTheBuffer(): void {
    $recorder = new Recorder();

    $handle = $recorder->openLookup('render', ['page'], [], 'get');
    $recorder->recordOperation('render', 'get', '', 'db', 1, 1, 1, 0, 'cid');
    $recorder->closeLookup($handle, TRUE, 100);

    $first = $recorder->drain();
    $this->assertCount(1, $first['ops']);
    $this->assertCount(1, $first['lookups']);

    $second = $recorder->drain();
    $this->assertSame([], $second['ops']);
    $this->assertSame([], $second['lookups']);
  }

  /**
   * Reads the CPU this process has consumed since it started.
   *
   * @return float
   *   User plus system CPU time in milliseconds.
   */
  private static function processCpuMs(): float {
    $usage = getrusage();

    return ($usage['ru_utime.tv_sec'] ?? 0) * 1000
      + ($usage['ru_utime.tv_usec'] ?? 0) / 1000
      + ($usage['ru_stime.tv_sec'] ?? 0) * 1000
      + ($usage['ru_stime.tv_usec'] ?? 0) / 1000;
  }

  /**
   * Spends CPU, rather than waiting, for a given number of milliseconds.
   *
   * Sleeping would prove nothing: it costs wall time and no CPU at all, which
   * is precisely the distinction the figure under test is drawing.
   *
   * @param float $milliseconds
   *   How long to keep the processor busy.
   */
  private static function burnCpu(float $milliseconds): void {
    $until = hrtime(TRUE) + (int) ($milliseconds * 1000000);
    $seed = 'cache_lens';

    while (hrtime(TRUE) < $until) {
      $seed = hash('sha256', $seed);
    }
  }

}
