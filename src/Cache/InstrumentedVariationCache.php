<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Cache;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Cache\VariationCacheInterface;
use Drupal\cache_lens\Recorder\RecorderInterface;

/**
 * Groups the backend operations of one logical variation cache lookup.
 *
 * The cache contexts arrive as an argument here, which means attribution is
 * structural rather than guessed from timing: every backend operation recorded
 * between the open and the close of a lookup belongs to it by construction,
 * and no cache ID ever has to be parsed.
 *
 * Drupal 11 added getMultiple() to the interface. Implementing it here keeps
 * one class compatible with both branches; on Drupal 10 the inner cache simply
 * never receives the call.
 */
final class InstrumentedVariationCache implements VariationCacheInterface {

  /**
   * Constructs an InstrumentedVariationCache.
   *
   * @param \Drupal\Core\Cache\VariationCacheInterface $inner
   *   The real variation cache.
   * @param string $bin
   *   The cache bin name.
   * @param \Drupal\cache_lens\Recorder\RecorderInterface $recorder
   *   The recorder collecting the request.
   */
  public function __construct(
    private readonly VariationCacheInterface $inner,
    private readonly string $bin,
    private readonly RecorderInterface $recorder,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function get(array $keys, CacheableDependencyInterface $initial_cacheability) {
    $handle = $this->open($keys, $initial_cacheability, 'get');
    $start = hrtime(TRUE);

    try {
      $result = $this->inner->get($keys, $initial_cacheability);
    }
    catch (\Throwable $e) {
      $this->close($handle, FALSE, hrtime(TRUE) - $start);
      throw $e;
    }

    $this->close($handle, $result !== FALSE, hrtime(TRUE) - $start);
    return $result;
  }

  /**
   * Looks up several items at once.
   *
   * Only present on Drupal 11; declared unconditionally so a single class
   * satisfies both interfaces.
   *
   * @param array $items
   *   The items to look up.
   *
   * @return array
   *   The results, keyed as the inner cache keys them.
   */
  public function getMultiple(array $items): array {
    if (!method_exists($this->inner, 'getMultiple')) {
      return [];
    }

    // One lookup per item, not one for the batch. A batch is several questions
    // asked at once, and recording it as a single lookup threw away the keys
    // and the contexts of everything in it — so the fragment table could not
    // name what had been looked up, "what this page varies by" lost those
    // contexts entirely, and the batch's round trips were divided by one
    // instead of by the number of fragments they answered.
    $handles = $this->openBatch($items);
    $start = hrtime(TRUE);

    try {
      $result = $this->inner->getMultiple($items);
    }
    catch (\Throwable $e) {
      $this->closeBatch($handles, [], hrtime(TRUE) - $start);
      throw $e;
    }

    $this->closeBatch($handles, $result, hrtime(TRUE) - $start);
    return $result;
  }

  /**
   * Opens one lookup per item of a batch.
   *
   * @param array $items
   *   The batch as core passes it: each item a [keys, cacheability] pair.
   *
   * @return array
   *   Lookup handles, keyed as $items was.
   */
  private function openBatch(array $items): array {
    try {
      $entries = [];
      foreach ($items as $index => $item) {
        // Read defensively: the shape is core's, and an item that does not
        // match it must cost the caller nothing.
        $keys = is_array($item) && is_array($item[0] ?? NULL) ? $item[0] : [];
        $cacheability = is_array($item) ? ($item[1] ?? NULL) : NULL;

        $entries[$index] = [
          'keys' => $keys,
          'contexts' => $cacheability instanceof CacheableDependencyInterface
            ? $cacheability->getCacheContexts()
            : [],
        ];
      }

      return $this->recorder->openLookupBatch($this->bin, $entries, 'get');
    }
    catch (\Throwable) {
      $this->fail();
      return [];
    }
  }

  /**
   * Closes every lookup of a batch, marking the ones that produced data.
   *
   * @param array $handles
   *   The handles openBatch() returned.
   * @param array $result
   *   What the inner cache returned, keyed by the index of the item it answers.
   * @param int $durationNs
   *   The elapsed time of the whole batch.
   */
  private function closeBatch(array $handles, array $result, int $durationNs): void {
    // The batch was one call, so its duration belongs to the batch rather than
    // to any one member. Splitting it evenly keeps the per-bin time total
    // unchanged, which is what the rest of the report is built on.
    $share = $handles === [] ? 0 : intdiv($durationNs, count($handles));

    foreach ($handles as $index => $handle) {
      $this->close($handle, isset($result[$index]), $share);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function set(array $keys, $data, CacheableDependencyInterface $cacheability, CacheableDependencyInterface $initial_cacheability): void {
    // A logical set re-walks the redirect chain before writing, so it can cost
    // several reads on top of the writes. Recording it as a lookup is what
    // makes that amplification visible.
    $handle = $this->open($keys, $cacheability, 'set');
    $start = hrtime(TRUE);

    try {
      $this->inner->set($keys, $data, $cacheability, $initial_cacheability);
    }
    finally {
      $this->close($handle, FALSE, hrtime(TRUE) - $start);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function delete(array $keys, CacheableDependencyInterface $initial_cacheability): void {
    $handle = $this->open($keys, $initial_cacheability, 'delete');
    $start = hrtime(TRUE);

    try {
      $this->inner->delete($keys, $initial_cacheability);
    }
    finally {
      $this->close($handle, FALSE, hrtime(TRUE) - $start);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function invalidate(array $keys, CacheableDependencyInterface $initial_cacheability): void {
    $handle = $this->open($keys, $initial_cacheability, 'invalidate');
    $start = hrtime(TRUE);

    try {
      $this->inner->invalidate($keys, $initial_cacheability);
    }
    finally {
      $this->close($handle, FALSE, hrtime(TRUE) - $start);
    }
  }

  /**
   * Opens a lookup, swallowing any instrumentation failure.
   *
   * @param array $keys
   *   The cache keys of the element.
   * @param \Drupal\Core\Cache\CacheableDependencyInterface|null $cacheability
   *   The cacheability carrying the contexts, when available.
   * @param string $op
   *   The logical operation name.
   *
   * @return int
   *   The lookup handle, or -1 when nothing was recorded.
   */
  private function open(array $keys, ?CacheableDependencyInterface $cacheability, string $op): int {
    try {
      return $this->recorder->openLookup(
        $this->bin,
        $keys,
        $cacheability?->getCacheContexts() ?? [],
        $op,
      );
    }
    catch (\Throwable) {
      $this->fail();
      return -1;
    }
  }

  /**
   * Closes a lookup, swallowing any instrumentation failure.
   *
   * @param int $handle
   *   The lookup handle.
   * @param bool $hit
   *   Whether the lookup produced data.
   * @param int $durationNs
   *   The elapsed time in nanoseconds.
   */
  private function close(int $handle, bool $hit, int $durationNs): void {
    try {
      $this->recorder->closeLookup($handle, $hit, $durationNs);
    }
    catch (\Throwable) {
      $this->fail();
    }
  }

  /**
   * Reports an instrumentation failure without ever throwing.
   */
  private function fail(): void {
    try {
      $this->recorder->recordFailure();
    }
    catch (\Throwable) {
      // Nothing left to do.
    }
  }

}
