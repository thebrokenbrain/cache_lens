<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Cache;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheFactoryInterface;
use Drupal\Core\Cache\ChainedFastBackend;
use Drupal\cache_lens\Recorder\RecorderInterface;
use Drupal\cache_lens\Sampler\SamplerInterface;

/**
 * Separates the two tiers of a chained bin so hits can be attributed.
 *
 * Instrumenting a chained bin from the outside only reports hit or miss, which
 * hides the question that matters on a remote cache: was this served from APCu
 * inside the container, or did it cross the network to Redis? Those are not
 * variations of the same event, they differ by three orders of magnitude.
 *
 * The tiers are read back from the backend core just built, rather than
 * rebuilt from settings, so that every decision about which services to use
 * and whether to chain at all stays with core. If core ever renames those
 * properties the tier detail is lost and the bin is measured as a whole, which
 * is a degraded report rather than a broken site.
 */
final class InstrumentedChainedFastBackendFactory implements CacheFactoryInterface {

  /**
   * Constructs an InstrumentedChainedFastBackendFactory.
   *
   * @param \Drupal\Core\Cache\CacheFactoryInterface $inner
   *   The real chained fast backend factory.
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

    if (!$this->sampler->isActive() || !$backend instanceof ChainedFastBackend) {
      return $backend;
    }

    // Splitting the tiers means handing the site a ChainedFastBackend this
    // class built, not the one core did. That is safe for core's own class and
    // is not safe for a subclass: whatever the subclass added would be
    // silently dropped, and the site would run on an object it never asked
    // for. A subclass is measured as a whole bin instead, which is a less
    // detailed report rather than a changed site.
    if ($backend::class !== ChainedFastBackend::class) {
      return new InstrumentedBackend($backend, (string) $bin, $this->recorder);
    }

    try {
      $tiers = $this->extractTiers($backend);
      if ($tiers === NULL) {
        return $backend;
      }

      [$consistent, $fast] = $tiers;

      $chained = new ChainedFastBackend(
        new InstrumentedBackend(
          $consistent,
          (string) $bin,
          $this->recorder,
          'l2',
          trips: RelayTripCounter::forBackend($consistent),
        ),
        new InstrumentedBackend($fast, (string) $bin, $this->recorder, 'l1'),
        (string) $bin,
      );

      return new InstrumentedBackend(
        $chained,
        (string) $bin,
        $this->recorder,
        'chain',
        BackendProfile::chained($backend::class),
      );
    }
    catch (\Throwable) {
      // Fail open: return exactly what core built.
      return $backend;
    }
  }

  /**
   * Reads the two tiers out of a chained backend.
   *
   * @param \Drupal\Core\Cache\ChainedFastBackend $backend
   *   The backend core just built.
   *
   * @return array|null
   *   The consistent and fast backends, or NULL when they cannot be read.
   */
  private function extractTiers(ChainedFastBackend $backend): ?array {
    $reflection = new \ReflectionObject($backend);

    if (!$reflection->hasProperty('consistentBackend') || !$reflection->hasProperty('fastBackend')) {
      return NULL;
    }

    $consistent = $reflection->getProperty('consistentBackend')->getValue($backend);
    $fast = $reflection->getProperty('fastBackend')->getValue($backend);

    if (!$consistent instanceof CacheBackendInterface || !$fast instanceof CacheBackendInterface) {
      return NULL;
    }

    return [$consistent, $fast];
  }

}
