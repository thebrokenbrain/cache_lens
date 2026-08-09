<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Support;

use Drupal\cache_lens\Recorder\RecorderInterface;

/**
 * A recorder that fails on every single call.
 *
 * The module promises that instrumentation can never cost a caller its value.
 * The only way to hold it to that promise is to hand it a recorder that is
 * broken in the worst way available: one where even the failure reporting path
 * throws. Every method counts its invocation before failing, so a test can tell
 * "the recorder was called and the call was survived" from "the recorder was
 * never reached at all".
 */
final class ThrowingRecorder implements RecorderInterface {

  /**
   * How many times this recorder has been called.
   */
  private int $calls = 0;

  /**
   * Returns how many calls this recorder has refused to serve.
   *
   * @return int
   *   The number of invocations, successful or not.
   */
  public function getCallCount(): int {
    return $this->calls;
  }

  /**
   * {@inheritdoc}
   */
  public function recordOperation(string $bin, string $op, string $tier, string $locality, int $requested, int $hits, int $roundTrips, int $durationNs, string $cid, int $redirects = 0): void {
    $this->fail();
  }

  /**
   * {@inheritdoc}
   */
  public function registerBackend(string $bin, string $tier, string $class, string $label, string $locality, bool $estimated): void {
    $this->fail();
  }

  /**
   * {@inheritdoc}
   */
  public function openLookup(string $bin, array $keys, array $contexts, string $op, int $batch = -1): int {
    $this->fail();
  }

  /**
   * {@inheritdoc}
   */
  public function openLookupBatch(string $bin, array $entries, string $op): array {
    $this->fail();
  }

  /**
   * {@inheritdoc}
   */
  public function closeLookup(int $handle, bool $hit, int $durationNs): void {
    $this->fail();
  }

  /**
   * {@inheritdoc}
   */
  public function checksumNanoseconds(): int {
    $this->fail();
  }

  /**
   * {@inheritdoc}
   */
  public function recordChecksum(int $tagCount, int $durationNs, bool $queried): void {
    $this->fail();
  }

  /**
   * {@inheritdoc}
   */
  public function recordFailure(): void {
    $this->fail();
  }

  /**
   * {@inheritdoc}
   */
  public function isCollecting(): bool {
    $this->fail();
  }

  /**
   * {@inheritdoc}
   */
  public function drain(): array {
    $this->fail();
  }

  /**
   * Counts the call and then refuses to serve it.
   *
   * @throws \RuntimeException
   *   Always.
   */
  private function fail(): never {
    $this->calls++;
    throw new \RuntimeException('The recorder is deliberately broken.');
  }

}
