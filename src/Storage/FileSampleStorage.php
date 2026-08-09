<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Storage;

use Drupal\Component\FileSecurity\FileSecurity;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Stores samples as JSON files under a directory.
 *
 * This is the storage to use when APCu is unavailable, or when several
 * containers share a volume and the interface has to see all of them rather
 * than only the samples of whichever container answered.
 */
final class FileSampleStorage implements SampleStorageInterface {

  /**
   * Extension of a stored sample.
   */
  private const EXTENSION = '.cache-lens.json';

  /**
   * Constructs a FileSampleStorage.
   *
   * @param string $directory
   *   Where samples are written.
   * @param int $capacity
   *   How many samples are kept before the oldest are pruned.
   */
  public function __construct(
    private readonly string $directory,
    private readonly int $capacity = 100,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function isAvailable(): bool {
    // 0700 rather than 0775. Samples carry cache IDs and request paths, which
    // the module treats as sensitive everywhere else, and the default
    // directory sits under the shared system temporary path where every other
    // account on the host can reach it.
    if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, TRUE) && !is_dir($this->directory)) {
      return FALSE;
    }

    // Protected whether this call created the directory or found one already
    // there. Doing it only on creation left every directory that outlived a
    // deployment, or that an operator made by hand, unprotected for good — and
    // the one an operator makes by hand is exactly the one pointed somewhere
    // unusual.
    $this->protect();

    return is_writable($this->directory);
  }

  /**
   * Denies web access to the directory, in case it sits inside the docroot.
   *
   * Nothing stops an operator pointing storage_directory somewhere the web
   * server serves, and a sample is a diagnostic record of real traffic. Core
   * ships the rules for exactly this, so they are used rather than reinvented.
   */
  private function protect(): void {
    try {
      // writeHtaccess() returns early when the file is already there, so this
      // is cheap enough to run on every availability check.
      FileSecurity::writeHtaccess($this->directory);
      @chmod($this->directory, 0700);
    }
    catch (\Throwable) {
      // A directory that cannot be protected is still usable; the status
      // report already tells the operator where the samples are being kept.
    }
  }

  /**
   * {@inheritdoc}
   */
  public function describe(): string {
    // Translated: it is shown on four screens, including the site status
    // report, and it was the one sentence there that stayed in English.
    return (string) new TranslatableMarkup('JSON files in @directory', ['@directory' => $this->directory]);
  }

  /**
   * {@inheritdoc}
   */
  public function save(array $sample): void {
    if (!$this->isAvailable()) {
      return;
    }

    $id = (string) ($sample['id'] ?? '');
    if ($id === '' || !preg_match('/^[a-zA-Z0-9_-]+$/', $id)) {
      return;
    }

    $encoded = json_encode($sample);
    if ($encoded === FALSE) {
      return;
    }

    $time = (float) ($sample['time'] ?? 0.0);

    // A temporary file plus rename keeps a concurrent reader from ever seeing
    // half a sample.
    $target = $this->path($id, $time);
    $temporary = $target . '.' . getmypid() . '.tmp';
    if (@file_put_contents($temporary, $encoded) !== FALSE) {
      // Written before the rename, so a sample is never briefly readable by
      // other accounts on the host under its final name.
      @chmod($temporary, 0600);
      @rename($temporary, $target);
    }

    $this->prune();
  }

  /**
   * {@inheritdoc}
   */
  public function listSummaries(int $limit = 100): array {
    $summaries = [];
    foreach ($this->files() as $file) {
      $sample = $this->read($file);
      if ($sample === NULL) {
        continue;
      }
      unset($sample['operations'], $sample['lookups'], $sample['hot_lookups'], $sample['contexts']);
      $summaries[] = $sample;
    }

    usort($summaries, static fn (array $a, array $b): int => ($b['time'] ?? 0) <=> ($a['time'] ?? 0));

    return array_slice($summaries, 0, $limit);
  }

  /**
   * {@inheritdoc}
   */
  public function load(string $id): ?array {
    if (!preg_match('/^[a-zA-Z0-9_-]+$/', $id)) {
      return NULL;
    }

    $file = $this->find($id);

    return $file === NULL ? NULL : $this->read($file);
  }

  /**
   * {@inheritdoc}
   */
  public function clear(): void {
    foreach ($this->files() as $file) {
      @unlink($file);
    }
  }

  /**
   * Deletes the oldest samples once the directory is over capacity.
   */
  private function prune(): void {
    $files = $this->files();
    if (count($files) <= $this->capacity) {
      return;
    }

    // Sorted by name, which sorts by time: a sample identifier begins with a
    // fixed width microsecond timestamp precisely so that this can be a string
    // comparison. It used to sort by filemtime(), whose resolution is one
    // second, so every sample written within the same second tied and usort()
    // fell back to the order glob() happened to return — which for random
    // hexadecimal names is alphabetical, and has nothing to do with age. The
    // effect was the opposite of the one intended: the newest samples were
    // deleted and the oldest kept, so the request an administrator had just
    // measured vanished from a report promising "newest first".
    //
    // Reading each file for its stored time would order them correctly and is
    // still the wrong answer: prune() runs inside the request being measured,
    // and opening a hundred samples of up to a megabyte there would distort
    // the measurement.
    sort($files, SORT_STRING);
    foreach (array_slice($files, 0, count($files) - $this->capacity) as $file) {
      @unlink($file);
    }
  }

  /**
   * Lists the stored sample files.
   *
   * @return array
   *   Absolute paths of stored samples.
   */
  private function files(): array {
    $files = glob($this->directory . '/*' . self::EXTENSION);
    return $files === FALSE ? [] : $files;
  }

  /**
   * Builds the path of one sample.
   *
   * @param string $id
   *   The sample identifier.
   * @param float $time
   *   When the request was taken, as a Unix timestamp with microseconds.
   *
   * @return string
   *   The absolute path.
   */
  private function path(string $id, float $time): string {
    // The name begins with a fixed width microsecond timestamp so that sorting
    // the names sorts the samples by age. That is what lets prune() decide
    // what to discard without opening anything: it runs inside the request
    // being measured, and reading a hundred samples of up to a megabyte there
    // would distort the very measurement the module exists to take.
    return sprintf('%s/%013x-%s%s', $this->directory, (int) round($time * 1000000), $id, self::EXTENSION);
  }

  /**
   * Finds the stored file of one sample, whenever it was written.
   *
   * @param string $id
   *   The sample identifier.
   *
   * @return string|null
   *   The absolute path, or NULL when no sample has that identifier.
   */
  private function find(string $id): ?string {
    $matches = glob($this->directory . '/*-' . $id . self::EXTENSION);

    return $matches === FALSE || $matches === [] ? NULL : $matches[0];
  }

  /**
   * Reads and decodes one sample file.
   *
   * @param string $file
   *   The absolute path.
   *
   * @return array|null
   *   The sample, or NULL when unreadable.
   */
  private function read(string $file): ?array {
    if (!is_file($file)) {
      return NULL;
    }
    $contents = @file_get_contents($file);
    if ($contents === FALSE) {
      return NULL;
    }
    $decoded = json_decode($contents, TRUE);
    return is_array($decoded) ? $decoded : NULL;
  }

}
