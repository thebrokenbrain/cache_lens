<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Kernel;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Tests\cache_lens\Support\ArrayBackend;
use Drupal\cache_lens\Cache\BackendProfile;
use Drupal\cache_lens\Cache\InstrumentedBackend;
use Drupal\cache_lens\Cache\InstrumentedCacheFactory;
use Drupal\cache_lens\Cache\InstrumentedCacheTagsChecksum;
use Drupal\cache_lens\Cache\InstrumentedChainedFastBackendFactory;
use Drupal\cache_lens\Cache\InstrumentedVariationCache;
use Drupal\cache_lens\Cache\InstrumentedVariationCacheFactory;
use Drupal\cache_lens\Recorder\Recorder;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the module gets in front of the cache without getting in the way.
 *
 * Decoration is the only interception point that sees every cache operation
 * without patching core, and the price of that reach is that a mistake here is
 * a mistake on every request of the site. So the suite asserts both halves: the
 * services really are decorated, and a decorated bin answers exactly what the
 * bare one would have answered.
 *
 * @group cache_lens
 */
#[RunTestsInSeparateProcesses]
final class CacheFactoryDecorationTest extends CacheLensKernelTestBase {

  /**
   * All four cache services the module knows how to measure are decorated.
   */
  public function testTheCacheServicesAreDecorated(): void {
    $this->assertInstanceOf(
      InstrumentedCacheFactory::class,
      $this->container->get('cache_factory'),
    );
    $this->assertInstanceOf(
      InstrumentedChainedFastBackendFactory::class,
      $this->container->get('cache.backend.chainedfast'),
    );
    $this->assertInstanceOf(
      InstrumentedVariationCacheFactory::class,
      $this->container->get('variation_cache_factory'),
    );
    $this->assertInstanceOf(
      InstrumentedCacheTagsChecksum::class,
      $this->container->get('cache_tags.invalidator.checksum'),
    );
  }

  /**
   * A sampled request wraps the bins it can say something about.
   */
  public function testSampledRequestWrapsTheBin(): void {
    $this->assertTrue($this->container->get('cache_lens.sampler')->isActive());

    $bin = $this->binUnderTest();

    $this->assertInstanceOf(InstrumentedBackend::class, $bin);
    $this->assertInstanceOf(ArrayBackend::class, $bin->getInnerBackend());
    $this->assertSame(BackendProfile::UNKNOWN, $bin->getProfile()->locality);
  }

  /**
   * The same bin is only ever wrapped once.
   *
   * The factory is consulted far more than once per request, and a fresh
   * wrapper per call would be the garbage the module claims not to produce.
   */
  public function testWrappersAreReused(): void {
    $factory = $this->container->get('cache_factory');

    $this->assertSame($factory->get(self::TEST_BIN), $factory->get(self::TEST_BIN));
  }

  /**
   * Memory bins are left alone even while sampling.
   *
   * They perform no round trips, so there is nothing to measure, and on Drupal
   * 11 cache.memory is type hinted as MemoryCacheInterface by entity storage:
   * handing back a plain backend wrapper would be a fatal error at container
   * build time rather than a missing data point.
   */
  public function testMemoryBinsAreNotWrapped(): void {
    $bin = $this->container->get('cache_factory')->get('default');

    $this->assertNotInstanceOf(InstrumentedBackend::class, $bin);
  }

  /**
   * The variation cache is wrapped so logical lookups can be told apart.
   */
  public function testTheVariationCacheIsWrapped(): void {
    $cache = $this->container->get('variation_cache_factory')->get(self::TEST_BIN);

    $this->assertInstanceOf(InstrumentedVariationCache::class, $cache);
  }

  /**
   * A wrapped bin answers exactly what the bare backend would have answered.
   *
   * This is the assertion the whole module rests on. Every method of the
   * wrapper runs the real operation first and records afterwards, and the only
   * way to be sure of it is to run the same script against both and compare the
   * transcripts.
   */
  public function testTheWrapperBehavesLikeTheBareBackend(): void {
    $wrapped = $this->binUnderTest();
    $this->assertInstanceOf(InstrumentedBackend::class, $wrapped);

    $this->assertSame(
      $this->exercise(new ArrayBackend()),
      $this->exercise($wrapped),
    );
  }

  /**
   * Operations performed on a wrapped bin reach the recorder.
   */
  public function testOperationsReachTheRecorder(): void {
    $recorder = $this->container->get('cache_lens.recorder');
    $this->assertInstanceOf(Recorder::class, $recorder);

    $bin = $this->binUnderTest();
    $bin->set('measured', 'value');
    $bin->get('measured');
    $bin->get('never-written');

    $ops = array_values(array_filter(
      $recorder->drain()['ops'],
      static fn (array $op): bool => $op[Recorder::OP_BIN] === self::TEST_BIN,
    ));

    $this->assertSame(
      ['set', 'get', 'get'],
      array_column($ops, Recorder::OP_NAME),
    );
    $this->assertSame([0, 1, 0], array_column($ops, Recorder::OP_HITS));
    $this->assertSame(
      BackendProfile::UNKNOWN,
      $ops[0][Recorder::OP_LOCALITY],
    );
  }

  /**
   * Runs one scripted sequence of cache operations against a backend.
   *
   * @param \Drupal\Core\Cache\CacheBackendInterface&\Drupal\Core\Cache\CacheTagsInvalidatorInterface $backend
   *   The backend to exercise. It has to answer tag invalidations as well,
   *   because that is one of the behaviours being compared.
   *
   * @return array
   *   A transcript of everything the backend returned along the way.
   */
  private function exercise(CacheBackendInterface&CacheTagsInvalidatorInterface $backend): array {
    $transcript = [];

    $backend->set('alpha', 'A');
    $backend->setMultiple([
      'beta' => ['data' => ['b' => 1], 'tags' => ['cache_lens_test:beta']],
      'gamma' => ['data' => 'C', 'expire' => Cache::PERMANENT],
    ]);

    $transcript['get a stored item'] = $this->describe($backend->get('alpha'));
    $transcript['get an item nobody wrote'] = $this->describe($backend->get('missing'));

    $cids = ['alpha', 'beta', 'missing'];
    $found = $backend->getMultiple($cids);
    $transcript['getMultiple returns'] = array_keys($found);
    $transcript['getMultiple leaves behind'] = array_values($cids);

    $backend->delete('alpha');
    $transcript['get a deleted item'] = $this->describe($backend->get('alpha'));

    $backend->invalidate('gamma');
    $transcript['get an invalidated item'] = $this->describe($backend->get('gamma'));
    $transcript['get it allowing invalid'] = $this->describe($backend->get('gamma', TRUE));

    $backend->invalidateTags(['cache_lens_test:beta']);
    $transcript['get an item invalidated by tag'] = $this->describe($backend->get('beta'));

    $backend->set('delta', 'D');
    $backend->invalidateAll();
    $transcript['get after invalidateAll'] = $this->describe($backend->get('delta'));

    $backend->deleteAll();
    $cids = ['beta', 'gamma', 'delta'];
    $transcript['getMultiple after deleteAll'] = array_keys($backend->getMultiple($cids));

    return $transcript;
  }

  /**
   * Reduces a cache item to the parts a caller actually observes.
   *
   * @param mixed $item
   *   Whatever the backend returned.
   *
   * @return array
   *   The observable outcome of the read.
   */
  private function describe(mixed $item): array {
    if ($item === FALSE) {
      return ['hit' => FALSE];
    }

    return ['hit' => TRUE, 'data' => $item->data, 'valid' => $item->valid];
  }

}
