<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Cache;

use Drupal\Core\Cache\CacheFactoryInterface;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\Cache\MemoryCache\MemoryCacheInterface;
use Drupal\cache_lens\Recorder\RecorderInterface;
use Drupal\cache_lens\Sampler\SamplerInterface;

/**
 * Wraps every cache bin the site asks for, but only when sampling.
 *
 * This is the bifurcation point of the whole module. On an unsampled request
 * the caller gets the real backend, unwrapped, and nothing else happens: no
 * per operation decision, no allocation, no indirection.
 */
final class InstrumentedCacheFactory implements CacheFactoryInterface {

  /**
   * Already wrapped bins.
   *
   * The factory is consulted far more than once per request, so wrappers are
   * memoised: allocating a new one per call is where the real garbage pressure
   * would come from.
   *
   * @var array<string, \Drupal\Core\Cache\CacheBackendInterface>
   */
  private array $wrapped = [];

  /**
   * Constructs an InstrumentedCacheFactory.
   *
   * @param \Drupal\Core\Cache\CacheFactoryInterface $inner
   *   The real cache factory.
   * @param \Drupal\cache_lens\Sampler\SamplerInterface $sampler
   *   The sampling decision.
   * @param \Drupal\cache_lens\Recorder\RecorderInterface $recorder
   *   The recorder collecting the request.
   */
  public function __construct(
    private readonly CacheFactoryInterface $inner,
    private readonly SamplerInterface $sampler,
    private readonly RecorderInterface $recorder,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function get($bin) {
    $backend = $this->inner->get($bin);

    if (!$this->sampler->isActive()) {
      return $backend;
    }

    // A chained bin arrives already instrumented, with its two tiers wrapped
    // separately. Wrapping it again would double count every operation.
    if ($backend instanceof InstrumentedBackend) {
      return $backend;
    }

    // Memory bins are left alone for two reasons. They perform no round trips,
    // so there is nothing to measure, and on Drupal 11 cache.memory is
    // declared as MemoryCacheInterface and type hinted as such by entity
    // storage: handing back a plain CacheBackendInterface wrapper would be a
    // fatal TypeError at container build time.
    if ($backend instanceof MemoryCacheInterface || $backend instanceof MemoryBackend) {
      return $backend;
    }

    $key = (string) $bin;
    if (isset($this->wrapped[$key])) {
      return $this->wrapped[$key];
    }

    try {
      return $this->wrapped[$key] = new InstrumentedBackend(
        $backend,
        $key,
        $this->recorder,
        trips: RelayTripCounter::forBackend($backend),
      );
    }
    catch (\Throwable) {
      // Fail open: an unwrapped bin costs a data point, a broken bin costs the
      // site.
      return $backend;
    }
  }

}
