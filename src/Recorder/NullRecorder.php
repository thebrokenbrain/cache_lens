<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Recorder;

/**
 * The recorder used when the request is not sampled.
 *
 * It exists so that nothing downstream has to null check, and every method is
 * an empty body the opcode cache can inline away.
 */
final class NullRecorder implements RecorderInterface {

  /**
   * {@inheritdoc}
   */
  public function recordOperation(string $bin, string $op, string $tier, string $locality, int $requested, int $hits, int $roundTrips, int $durationNs, string $cid, int $redirects = 0): void {}

  /**
   * {@inheritdoc}
   */
  public function registerBackend(string $bin, string $tier, string $class, string $label, string $locality, bool $estimated): void {}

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
    return 0;
  }

  /**
   * {@inheritdoc}
   */
  public function recordChecksum(int $tagCount, int $durationNs, bool $queried): void {}

  /**
   * {@inheritdoc}
   */
  public function recordFailure(): void {}

  /**
   * {@inheritdoc}
   */
  public function isCollecting(): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function drain(): array {
    return [];
  }

}
