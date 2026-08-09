<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Recorder;

/**
 * Collects cache activity for the current request.
 *
 * Implementations are called on every single cache operation, so they must
 * stay allocation free and must never throw: callers wrap them in a try/catch
 * but a recorder that throws on every operation would still be a tax.
 */
interface RecorderInterface {

  /**
   * Records a single cache backend operation.
   *
   * @param string $bin
   *   The cache bin name.
   * @param string $op
   *   The operation name, for example "get" or "setMultiple".
   * @param string $tier
   *   The chained backend tier: "l1", "l2" or "" when not chained.
   * @param string $locality
   *   Where the backend lives: "local", "remote" or "db".
   * @param int $requested
   *   How many cache IDs the operation asked for.
   * @param int $hits
   *   How many cache IDs the operation returned.
   * @param int $roundTrips
   *   How many times the operation left the PHP process.
   * @param int $durationNs
   *   The wall time of the operation in nanoseconds.
   * @param string $cid
   *   A representative cache ID, for display.
   * @param int $redirects
   *   How many of the returned entries were cache redirects rather than data.
   *   A redirect is a signpost to another cache ID, so counting it as a hit
   *   inflates the hit ratio of exactly the bin under investigation.
   */
  public function recordOperation(string $bin, string $op, string $tier, string $locality, int $requested, int $hits, int $roundTrips, int $durationNs, string $cid, int $redirects = 0): void;

  /**
   * Declares which backend is serving a bin, once, when it is wrapped.
   *
   * Kept out of the per-operation record because it never changes within a
   * request, and because the report needs to name the backend and say whether
   * its round trip counts were verified or guessed.
   *
   * @param string $bin
   *   The cache bin name.
   * @param string $tier
   *   The chained tier: "l1", "l2", "chain" or "".
   * @param string $class
   *   The concrete backend class.
   * @param string $label
   *   A human readable name for the backend.
   * @param string $locality
   *   Where the backend lives.
   * @param bool $estimated
   *   Whether round trips for this backend are a pessimistic guess.
   */
  public function registerBackend(string $bin, string $tier, string $class, string $label, string $locality, bool $estimated): void;

  /**
   * Opens a logical variation cache lookup.
   *
   * Every operation recorded until the matching close belongs to this lookup,
   * which is what turns "289 gets" into "94 lookups costing 289 round trips".
   *
   * @param string $bin
   *   The cache bin name.
   * @param array $keys
   *   The cache keys identifying the element.
   * @param array $contexts
   *   The cache contexts declared for the element.
   * @param string $op
   *   The variation cache operation: "get", "set", "delete" or "invalidate".
   * @param int $batch
   *   The batch this lookup was resolved as part of, or -1 when it stands
   *   alone. Members of a batch share the cost of the one backend call that
   *   answered all of them.
   *
   * @return int
   *   A handle to pass to ::closeLookup(), or -1 when not recording.
   */
  public function openLookup(string $bin, array $keys, array $contexts, string $op, int $batch = -1): int;

  /**
   * Opens several lookups answered together by one call to the backend.
   *
   * Drupal 11 batches render cache lookups, and a batch is not one question:
   * it is several, asked at once because that is cheaper than asking them one
   * by one. Recording it as a single lookup lost the identity and the contexts
   * of everything in it, and divided the batch's round trips by one instead of
   * by the number of fragments it actually answered.
   *
   * @param string $bin
   *   The cache bin name.
   * @param array $entries
   *   One entry per lookup, each an array with "keys" and "contexts".
   * @param string $op
   *   The variation cache operation.
   *
   * @return array
   *   Handles to pass to ::closeLookup(), keyed as $entries was.
   */
  public function openLookupBatch(string $bin, array $entries, string $op): array;

  /**
   * Closes a logical variation cache lookup.
   *
   * @param int $handle
   *   The handle returned by ::openLookup().
   * @param bool $hit
   *   Whether the lookup returned data.
   * @param int $durationNs
   *   The wall time of the whole lookup in nanoseconds.
   */
  public function closeLookup(int $handle, bool $hit, int $durationNs): void;

  /**
   * Reports how long cache tag validation has taken so far this request.
   *
   * Validation runs inside the cache read being timed, so the backend wrapper
   * subtracts it from the operation it is about to record. Without that, the
   * same milliseconds are charged twice — once to the bin whose read triggered
   * the check, and once to the tag pseudo-bin — and the headline "time in
   * cache" is the sum of both.
   *
   * @return int
   *   Nanoseconds spent validating cache tags, cumulative for the request.
   */
  public function checksumNanoseconds(): int;

  /**
   * Records a cache tag checksum lookup.
   *
   * @param int $tagCount
   *   How many tags were validated.
   * @param int $durationNs
   *   The wall time in nanoseconds.
   * @param bool $queried
   *   Whether the checksum provider had to leave the process.
   */
  public function recordChecksum(int $tagCount, int $durationNs, bool $queried): void;

  /**
   * Reports a swallowed instrumentation failure.
   *
   * Past a threshold the recorder stops collecting, so a systematic failure
   * cannot turn into a systematic tax.
   */
  public function recordFailure(): void;

  /**
   * Returns whether the recorder is still collecting.
   *
   * @return bool
   *   TRUE when further operations will be recorded.
   */
  public function isCollecting(): bool;

  /**
   * Returns everything collected during the request.
   *
   * @return array
   *   The raw request data, ready for analysis.
   */
  public function drain(): array;

}
