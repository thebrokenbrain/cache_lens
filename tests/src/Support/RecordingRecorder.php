<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Support;

use Drupal\cache_lens\Recorder\RecorderInterface;

/**
 * A recorder that keeps every call so a test can read it back.
 *
 * The real recorder stores operations as positional arrays for the sake of the
 * garbage collector, which is the right trade for production and the wrong one
 * for an assertion: a test that indexed into those positions would be pinning
 * the storage layout rather than the behaviour under test. This double keeps
 * the same calls under names instead, so a failure reads as "the probe was
 * recorded as a get" rather than as a mismatch between two integers.
 */
final class RecordingRecorder implements RecorderInterface {

  /**
   * Every recorded operation, in order, keyed by argument name.
   *
   * @var array<int, array<string, mixed>>
   */
  private array $operations = [];

  /**
   * Every registered backend, in registration order.
   *
   * @var array<int, array<string, mixed>>
   */
  private array $backends = [];

  /**
   * How many failures were reported.
   */
  private int $failures = 0;

  /**
   * Returns the operations recorded so far.
   *
   * @return array<int, array<string, mixed>>
   *   One entry per recorded operation, in call order.
   */
  public function getOperations(): array {
    return $this->operations;
  }

  /**
   * Returns the last operation recorded.
   *
   * @return array<string, mixed>
   *   The most recent operation.
   */
  public function getLastOperation(): array {
    if ($this->operations === []) {
      throw new \RuntimeException('No operation was recorded at all.');
    }
    return $this->operations[array_key_last($this->operations)];
  }

  /**
   * Returns the backends registered so far.
   *
   * @return array<int, array<string, mixed>>
   *   One entry per registerBackend() call, in call order.
   */
  public function getBackends(): array {
    return $this->backends;
  }

  /**
   * Returns how many swallowed failures were reported.
   *
   * @return int
   *   The number of recordFailure() calls.
   */
  public function getFailureCount(): int {
    return $this->failures;
  }

  /**
   * {@inheritdoc}
   */
  public function recordOperation(string $bin, string $op, string $tier, string $locality, int $requested, int $hits, int $roundTrips, int $durationNs, string $cid, int $redirects = 0): void {
    $this->operations[] = [
      'bin' => $bin,
      'op' => $op,
      'tier' => $tier,
      'locality' => $locality,
      'requested' => $requested,
      'hits' => $hits,
      'round_trips' => $roundTrips,
      'duration_ns' => $durationNs,
      'cid' => $cid,
      'redirects' => $redirects,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function registerBackend(string $bin, string $tier, string $class, string $label, string $locality, bool $estimated): void {
    $this->backends[] = [
      'bin' => $bin,
      'tier' => $tier,
      'class' => $class,
      'label' => $label,
      'locality' => $locality,
      'estimated' => $estimated,
    ];
  }

  /**
   * Time recorded as spent validating cache tags.
   */
  private int $checksumNs = 0;

  /**
   * {@inheritdoc}
   */
  public function openLookup(string $bin, array $keys, array $contexts, string $op, int $batch = -1): int {
    return -1;
  }

  /**
   * {@inheritdoc}
   */
  public function openLookupBatch(string $bin, array $entries, string $op): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function closeLookup(int $handle, bool $hit, int $durationNs): void {}

  /**
   * {@inheritdoc}
   */
  public function checksumNanoseconds(): int {
    return $this->checksumNs;
  }

  /**
   * {@inheritdoc}
   */
  public function recordChecksum(int $tagCount, int $durationNs, bool $queried): void {
    // Accumulated rather than discarded: the backend wrapper subtracts this
    // from the operation it is timing, so a double that always answered zero
    // could not tell whether the subtraction happens.
    $this->checksumNs += $durationNs;
  }

  /**
   * {@inheritdoc}
   */
  public function recordFailure(): void {
    $this->failures++;
  }

  /**
   * {@inheritdoc}
   */
  public function isCollecting(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function drain(): array {
    return [
      'ops' => $this->operations,
      'backends' => $this->backends,
      'failures' => $this->failures,
    ];
  }

}
