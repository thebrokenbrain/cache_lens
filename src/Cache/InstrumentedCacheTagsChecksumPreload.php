<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Cache;

use Drupal\Core\Cache\CacheTagsChecksumPreloadInterface;

/**
 * Checksum decorator that satisfies an instanceof check for tag preloading.
 *
 * Drupal 11 lets a cache backend hand every tag it just read to the checksum
 * provider in one go, so validation can be batched. Backends discover that
 * capability with an instanceof check, so the decorator has to satisfy it or
 * the batching quietly stops happening.
 *
 * The forwarding itself lives in the parent, guarded by a method probe rather
 * than the interface, because on Drupal 10 the redis module aliases this
 * interface to an empty one and implementing it proves nothing.
 *
 * The interface does not exist on Drupal 10 core, and declaring a missing
 * interface is fatal at class load time, which is why this is a subclass the
 * service provider selects rather than a permanent part of the decorator.
 */
class InstrumentedCacheTagsChecksumPreload extends InstrumentedCacheTagsChecksum implements CacheTagsChecksumPreloadInterface {

}
