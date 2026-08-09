<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Storage;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Stores samples in an APCu ring buffer.
 *
 * The sequence counter is incremented atomically and each sample is written to
 * its own key, so two concurrent requests cannot overwrite each other's work
 * the way a single shared index would allow.
 *
 * APCu is per container. Behind a load balancer the interface only shows the
 * samples of whichever container served the admin request, which is why the
 * file storage exists as an alternative.
 */
final class ApcuSampleStorage implements SampleStorageInterface {

  /**
   * Key holding the sequence counter.
   */
  private const SEQUENCE_KEY = 'cache_lens:sequence';

  /**
   * Prefix of the summary entries.
   */
  private const SUMMARY_PREFIX = 'cache_lens:summary:';

  /**
   * Prefix of the full sample entries.
   */
  private const DETAIL_PREFIX = 'cache_lens:detail:';

  /**
   * Constructs an ApcuSampleStorage.
   *
   * @param int $capacity
   *   How many samples the ring buffer holds.
   * @param int $ttl
   *   How long a sample survives, in seconds.
   */
  public function __construct(
    private readonly int $capacity = 100,
    private readonly int $ttl = 3600,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function isAvailable(): bool {
    return \function_exists('apcu_enabled') && apcu_enabled();
  }

  /**
   * {@inheritdoc}
   */
  public function describe(): string {
    // Translated for the same reason as the file storage: this string is shown
    // on four screens, one of which is the site status report.
    return (string) new TranslatableMarkup('APCu ring buffer (per container)');
  }

  /**
   * {@inheritdoc}
   */
  public function save(array $sample): void {
    if (!$this->isAvailable()) {
      return;
    }

    // The counter is incremented atomically so two concurrent requests always
    // land in different slots.
    $sequence = apcu_inc(self::SEQUENCE_KEY, 1, $incremented);
    if (!$incremented) {
      return;
    }

    $slot = $sequence % $this->capacity;
    $id = (string) ($sample['id'] ?? '');
    // The same identifier rule file storage applies, so the two storages agree
    // on what a sample is. They did not: APCu accepted anything non-empty, so
    // an identifier that file storage refused was stored here and then handed
    // to the report, which builds a URL out of it.
    if (!preg_match('/^[a-zA-Z0-9_-]+$/', $id)) {
      return;
    }

    // The slot being reused still points at a full sample. Its own expiry
    // would eventually collect it, but with a short ring and a busy site the
    // detail entries accumulate far faster than they expire, and clear() can
    // no longer reach them once the summary is gone.
    $previous = apcu_fetch(self::SUMMARY_PREFIX . $slot, $found);
    if ($found && isset($previous['id'])) {
      apcu_delete(self::DETAIL_PREFIX . $previous['id']);
    }

    $summary = $sample;
    unset($summary['operations'], $summary['lookups'], $summary['hot_lookups'], $summary['contexts']);
    $summary['sequence'] = $sequence;

    apcu_store(self::SUMMARY_PREFIX . $slot, $summary, $this->ttl);
    apcu_store(self::DETAIL_PREFIX . $id, $sample, $this->ttl);
  }

  /**
   * {@inheritdoc}
   */
  public function listSummaries(int $limit = 100): array {
    if (!$this->isAvailable()) {
      return [];
    }

    $keys = [];
    for ($slot = 0; $slot < $this->capacity; $slot++) {
      $keys[] = self::SUMMARY_PREFIX . $slot;
    }

    $found = apcu_fetch($keys);
    if (!is_array($found)) {
      return [];
    }

    $summaries = array_values($found);
    usort($summaries, static fn (array $a, array $b): int => ($b['sequence'] ?? 0) <=> ($a['sequence'] ?? 0));

    return array_slice($summaries, 0, $limit);
  }

  /**
   * {@inheritdoc}
   */
  public function load(string $id): ?array {
    if (!$this->isAvailable()) {
      return NULL;
    }

    $sample = apcu_fetch(self::DETAIL_PREFIX . $id, $success);
    return $success && is_array($sample) ? $sample : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function clear(): void {
    if (!$this->isAvailable()) {
      return;
    }

    foreach ($this->listSummaries($this->capacity) as $summary) {
      if (isset($summary['id'])) {
        apcu_delete(self::DETAIL_PREFIX . $summary['id']);
      }
    }
    for ($slot = 0; $slot < $this->capacity; $slot++) {
      apcu_delete(self::SUMMARY_PREFIX . $slot);
    }
    apcu_delete(self::SEQUENCE_KEY);
  }

}
