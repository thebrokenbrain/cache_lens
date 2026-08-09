<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Cache;

use Drupal\Core\Cache\CacheTagsChecksumInterface;
use Drupal\Core\Cache\CacheTagsChecksumPreloadInterface;
use Drupal\Core\Cache\CacheTagsPurgeInterface;
use Drupal\cache_lens\Recorder\RecorderInterface;

/**
 * Picks the decorator that matches the interfaces core really offers.
 *
 * Tag preloading and tag purging arrived after Drupal 10 and did not arrive
 * together, so each capability lives in its own subclass. Declaring an
 * interface that does not exist is fatal at class load time, which is why this
 * cannot be one class with guarded methods.
 *
 * The choice is made here, when the service is built, rather than while the
 * container is being compiled — and that distinction is the whole point of
 * this class. On Drupal 10 the redis module polyfills the preload interface
 * with a class_alias that runs when its own checksum class is loaded, so
 * whether the interface exists depends on whether that file has been read yet.
 * Deciding at compile time therefore recorded whichever answer happened to be
 * true at that instant, and baked a class name into the container that could be
 * fatal to load later: a functional test site chose the preload subclass and
 * then died with "Interface CacheTagsChecksumPreloadInterface not found" on the
 * first request.
 *
 * By the time this factory runs, the decorated service has already been built —
 * Symfony resolves arguments before calling a factory — so on a site whose
 * checksum provider comes from redis, its file has been read and the alias is
 * in place. The answer is stable because the thing it depends on has already
 * happened.
 */
final class InstrumentedCacheTagsChecksumFactory {

  /**
   * Builds the decorator for this site.
   *
   * @param \Drupal\Core\Cache\CacheTagsChecksumInterface $inner
   *   The real checksum provider.
   * @param \Drupal\cache_lens\Recorder\RecorderInterface $recorder
   *   The recorder collecting the request.
   *
   * @return \Drupal\cache_lens\Cache\InstrumentedCacheTagsChecksum
   *   A decorator implementing exactly the interfaces the provider needs.
   */
  public static function create(CacheTagsChecksumInterface $inner, RecorderInterface $recorder): InstrumentedCacheTagsChecksum {
    if (!interface_exists(CacheTagsChecksumPreloadInterface::class)) {
      return new InstrumentedCacheTagsChecksum($inner, $recorder);
    }

    return interface_exists(CacheTagsPurgeInterface::class)
      ? new InstrumentedCacheTagsChecksumPurge($inner, $recorder)
      : new InstrumentedCacheTagsChecksumPreload($inner, $recorder);
  }

}
