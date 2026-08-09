<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Support;

use Drupal\cache_lens\Storage\SampleStorageInterface;

/**
 * Keeps samples in memory so a test never touches APCu or the filesystem.
 *
 * The production storages both outlive the process they were written from,
 * which is exactly what a test must not do: a sample left behind in APCu or in
 * the system temporary directory would leak into the next run.
 */
final class MemorySampleStorage implements SampleStorageInterface {

  /**
   * The stored samples, newest last, keyed by sample identifier.
   *
   * @var array<string, array>
   */
  private array $samples = [];

  /**
   * {@inheritdoc}
   */
  public function save(array $sample): void {
    $this->samples[(string) ($sample['id'] ?? count($this->samples))] = $sample;
  }

  /**
   * {@inheritdoc}
   */
  public function listSummaries(int $limit = 100): array {
    $summaries = [];
    foreach (array_reverse($this->samples) as $sample) {
      unset($sample['operations'], $sample['lookups']);
      $summaries[] = $sample;
      if (count($summaries) >= $limit) {
        break;
      }
    }
    return $summaries;
  }

  /**
   * {@inheritdoc}
   */
  public function load(string $id): ?array {
    return $this->samples[$id] ?? NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function clear(): void {
    $this->samples = [];
  }

  /**
   * {@inheritdoc}
   */
  public function isAvailable(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function describe(): string {
    return 'In-memory storage, for tests only.';
  }

}
