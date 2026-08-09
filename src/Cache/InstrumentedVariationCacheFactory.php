<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Cache;

use Drupal\Core\Cache\VariationCacheFactoryInterface;
use Drupal\cache_lens\Recorder\RecorderInterface;
use Drupal\cache_lens\Sampler\SamplerInterface;

/**
 * Wraps the variation caches so logical lookups can be told apart.
 *
 * A render cache lookup is not one cache operation. VariationCache follows a
 * chain of redirects, and every step is another sequential trip to the backend
 * whose address depends on the answer to the previous one. Without this
 * wrapper the report shows hundreds of gets with no way to tell that they were
 * really ninety lookups costing three trips each.
 */
final class InstrumentedVariationCacheFactory implements VariationCacheFactoryInterface {

  /**
   * Already wrapped bins.
   *
   * @var array<string, \Drupal\Core\Cache\VariationCacheInterface>
   */
  private array $bins = [];

  /**
   * Constructs an InstrumentedVariationCacheFactory.
   *
   * @param \Drupal\Core\Cache\VariationCacheFactoryInterface $inner
   *   The real variation cache factory.
   * @param \Drupal\cache_lens\Sampler\SamplerInterface $sampler
   *   The sampling decision.
   * @param \Drupal\cache_lens\Recorder\RecorderInterface $recorder
   *   The recorder collecting the request.
   */
  public function __construct(
    private readonly VariationCacheFactoryInterface $inner,
    private readonly SamplerInterface $sampler,
    private readonly RecorderInterface $recorder,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function get($bin) {
    $cache = $this->inner->get($bin);

    if (!$this->sampler->isActive()) {
      return $cache;
    }

    try {
      return $this->bins[$bin] ??= new InstrumentedVariationCache($cache, (string) $bin, $this->recorder);
    }
    catch (\Throwable) {
      return $cache;
    }
  }

}
