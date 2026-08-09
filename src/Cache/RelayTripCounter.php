<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Cache;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\redis\ClientFactory;

/**
 * Counts the round trips a Relay backed bin really made.
 *
 * Relay is the one supported client whose round trips cannot be derived at all.
 * It is a Redis client that also keeps a copy of the data in the PHP process's
 * own shared memory, kept fresh by Redis' client-side invalidation, so a read
 * may be answered without leaving the process — and whether it was is a
 * property of what happened to be cached at that instant, not of the operation
 * or of the backend.
 *
 * Measured on Relay 0.40.0 against a local Redis, reading 500 freshly written
 * keys one by one: the first pass cost 500 commands on the server and 5.7 ms,
 * the second cost zero commands and 0.1 ms. Deriving the figure reported 500
 * trips both times, overstating the second by all of it. On a real page the
 * error reached 36%.
 *
 * So for Relay the module stops deriving and starts measuring. The extension
 * exposes its own counters, and a "miss" is exactly the event this module
 * calls a round trip: a command the local cache could not answer, which went
 * to the server. Reading those counters costs about a microsecond, measured at
 * 1.1 µs per call over a thousand calls, which is affordable per operation in
 * a way that asking Redis anything never would be.
 */
final class RelayTripCounter {

  /**
   * Constructs a RelayTripCounter.
   *
   * @param object $client
   *   The Relay client the backend is using.
   */
  private function __construct(private readonly object $client) {}

  /**
   * Builds a counter for a backend, when that backend is Relay backed.
   *
   * @param \Drupal\Core\Cache\CacheBackendInterface $backend
   *   The backend about to be wrapped.
   *
   * @return self|null
   *   A counter, or NULL when this backend's trips have to be derived.
   */
  public static function forBackend(CacheBackendInterface $backend): ?self {
    if ($backend::class !== 'Drupal\redis\Cache\Relay') {
      return NULL;
    }

    try {
      // The client is shared, so asking the factory gets the same instance the
      // backend is using rather than opening a second connection.
      if (!class_exists(ClientFactory::class) || !ClientFactory::hasClient()) {
        return NULL;
      }

      $client = ClientFactory::getClient();
      if (!is_object($client) || !method_exists($client, 'stats')) {
        return NULL;
      }

      $counter = new self($client);

      // Only usable if the counters actually read back. A Relay build that
      // reports nothing must fall back to the derived figures rather than
      // report every operation as free.
      return $counter->misses() === NULL ? NULL : $counter;
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * Reads the running total of commands that had to leave the process.
   *
   * @return int|null
   *   The counter, or NULL when it cannot be read.
   */
  public function misses(): ?int {
    try {
      $stats = $this->client->stats();
      $misses = $stats['stats']['misses'] ?? NULL;

      return is_numeric($misses) ? (int) $misses : NULL;
    }
    catch (\Throwable) {
      return NULL;
    }
  }

}
