<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Cache;

use Drupal\Core\Cache\CacheTagsChecksumInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\cache_lens\Recorder\RecorderInterface;

/**
 * Measures what cache tag validation costs.
 *
 * This is the cost the rest of the report cannot see. Tag validation happens
 * inside the get() being timed, so a site whose bins live in Redis but whose
 * checksum provider still points at the database will charge those database
 * round trips to Redis. Measuring the provider separately is what tells the
 * two apart.
 *
 * Core caches checksums per request and only queries tags it has not seen yet,
 * so the same bookkeeping is mirrored here to tell a real lookup from one that
 * was answered from memory.
 */
class InstrumentedCacheTagsChecksum implements CacheTagsChecksumInterface, CacheTagsInvalidatorInterface {

  /**
   * Name under which tag validation appears in the per-bin table.
   *
   * It is not a cache bin, but its lookups are round trips like any other and
   * they are a large share of the total on a site whose bins are remote. The
   * earlier version timed them and left them out of the trip count, which made
   * every total an undercount.
   */
  public const PSEUDO_BIN = 'cache tags';

  /**
   * Where the real checksum provider stores its record.
   */
  private readonly string $locality;

  /**
   * Tags already resolved during this request.
   *
   * @var array<string, true>
   */
  private array $seenTags = [];

  /**
   * Tags a backend has handed over to be resolved with the next lookup.
   *
   * Core does not go and fetch these when they are registered; it folds them
   * into the next checksum calculation and resolves the whole set in one
   * command. Mirroring that here is what stops the pseudo bin reporting a
   * round trip per validation on a site whose backend preloads — which is
   * every Drupal 11 site, and every site on the redis or database backend,
   * because they all register the tags of everything they just read.
   *
   * @var array<int, string>
   *
   * @see \Drupal\Core\Cache\CacheTagsChecksumTrait::calculateChecksum()
   */
  private array $preloadedTags = [];

  /**
   * Constructs an InstrumentedCacheTagsChecksum.
   *
   * @param \Drupal\Core\Cache\CacheTagsChecksumInterface $inner
   *   The real checksum provider.
   * @param \Drupal\cache_lens\Recorder\RecorderInterface $recorder
   *   The recorder collecting the request.
   */
  public function __construct(
    protected readonly CacheTagsChecksumInterface $inner,
    protected readonly RecorderInterface $recorder,
  ) {
    $this->locality = BackendProfile::localityForChecksumClass($inner::class);

    try {
      $recorder->registerBackend(
        self::PSEUDO_BIN,
        '',
        $inner::class,
        BackendProfile::labelForClass($inner::class),
        $this->locality,
        FALSE,
      );
    }
    catch (\Throwable) {
      // Fail open, as everywhere else.
    }
  }

  /**
   * Returns the class of the real checksum provider.
   *
   * @return string
   *   The decorated provider class name.
   */
  public function getInnerClass(): string {
    return $this->inner::class;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentChecksum(array $tags) {
    $start = hrtime(TRUE);
    $checksum = $this->inner->getCurrentChecksum($tags);
    $this->record($tags, hrtime(TRUE) - $start);
    return $checksum;
  }

  /**
   * {@inheritdoc}
   */
  public function isValid($checksum, array $tags) {
    $start = hrtime(TRUE);
    $valid = $this->inner->isValid($checksum, $tags);
    $this->record($tags, hrtime(TRUE) - $start);
    return $valid;
  }

  /**
   * {@inheritdoc}
   */
  public function reset() {
    $this->seenTags = [];
    $this->preloadedTags = [];
    return $this->inner->reset();
  }

  /**
   * {@inheritdoc}
   */
  public function invalidateTags(array $tags) {
    if (!$this->inner instanceof CacheTagsInvalidatorInterface) {
      return;
    }
    // An invalidation makes the affected tags dirty again, so the next lookup
    // really will have to leave the process.
    foreach ($tags as $tag) {
      unset($this->seenTags[$tag]);
    }
    $this->inner->invalidateTags($tags);
  }

  /**
   * Forwards a tag preload hint when the real provider can use one.
   *
   * The interface alone cannot be trusted here. On Drupal 10 the redis module
   * declares an empty alias of the core preload interface so its checksum
   * class can implement it on both branches, which means an instanceof check
   * passes against a provider that has no such method. Probing for the method
   * is what the redis backend itself does, and it is the only reliable test.
   *
   * @param array $cache_tags
   *   The tags the backend is about to validate.
   */
  public function registerCacheTagsForPreload(array $cache_tags): void {
    // Held rather than marked as seen. Registering resolves nothing on its
    // own: the next checksum calculation is what fetches the whole set, and
    // that lookup is the one round trip they all cost between them.
    if ($cache_tags !== []) {
      $this->preloadedTags = array_merge($this->preloadedTags, array_values($cache_tags));
    }

    if (method_exists($this->inner, 'registerCacheTagsForPreload')) {
      $this->inner->registerCacheTagsForPreload($cache_tags);
    }
  }

  /**
   * Forwards provider specific methods the interfaces do not cover.
   *
   * @param string $name
   *   The method name.
   * @param array $arguments
   *   The method arguments.
   *
   * @return mixed
   *   Whatever the real provider returns.
   */
  public function __call(string $name, array $arguments) {
    return $this->inner->{$name}(...$arguments);
  }

  /**
   * Records one checksum lookup, swallowing any failure.
   *
   * @param array $tags
   *   The tags that were validated.
   * @param int $durationNs
   *   The elapsed time in nanoseconds.
   */
  protected function record(array $tags, int $durationNs): void {
    try {
      // Core returns early on an empty tag list without touching anything it
      // has been handed to preload, so this mirrors that first.
      if ($tags === []) {
        $this->recorder->recordChecksum(0, $durationNs, FALSE);
        return;
      }

      // The set core really resolved: what was asked for, plus whatever a
      // backend registered for preloading since the last lookup. All of it
      // comes back in one command, so the whole set costs one trip and only
      // when at least one of them had not been resolved already.
      $resolved = $this->preloadedTags === []
        ? $tags
        : array_unique(array_merge($tags, $this->preloadedTags));
      $this->preloadedTags = [];

      $fresh = FALSE;
      foreach ($resolved as $tag) {
        if (!isset($this->seenTags[$tag])) {
          $this->seenTags[$tag] = TRUE;
          $fresh = TRUE;
        }
      }
      $this->recorder->recordChecksum(count($tags), $durationNs, $fresh);

      // Core caches the answer per request, so only a lookup that had to go
      // and ask costs a trip. One trip covers the whole set of unseen tags:
      // both providers fetch them in a single command.
      $this->recorder->recordOperation(
        self::PSEUDO_BIN,
        'validate',
        '',
        $this->locality,
        count($tags),
        0,
        $fresh ? 1 : 0,
        $durationNs,
        '',
      );
    }
    catch (\Throwable) {
      try {
        $this->recorder->recordFailure();
      }
      catch (\Throwable) {
        // Nothing left to do.
      }
    }
  }

}
