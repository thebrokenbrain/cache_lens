<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Cache;

use Drupal\Core\Cache\CacheTagsPurgeInterface;

/**
 * Checksum decorator for providers that can purge their tag record.
 *
 * Purging is discovered with an instanceof check, so a decorator that omitted
 * the interface would quietly remove the ability to clear the tag record.
 * The interface arrived after Drupal 10, and separately from tag preloading,
 * so the two capabilities are declared in their own subclasses rather than
 * assumed to travel together.
 */
final class InstrumentedCacheTagsChecksumPurge extends InstrumentedCacheTagsChecksumPreload implements CacheTagsPurgeInterface {

  /**
   * {@inheritdoc}
   */
  public function purge(): void {
    // Probed rather than type checked, for the same reason preloading is: a
    // contrib provider can satisfy the interface without carrying the method.
    if (method_exists($this->inner, 'purge')) {
      $this->inner->purge();
    }
  }

}
