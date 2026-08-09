<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Storage;

use Drupal\Core\Site\Settings;

/**
 * Chooses where samples are kept.
 *
 * APCu is preferred because it costs nothing and disappears on its own, and
 * files are the fallback both when APCu is missing and when several containers
 * need to pool their samples on a shared volume.
 */
final class SampleStorageFactory {

  /**
   * Creates the configured storage.
   *
   * @return \Drupal\cache_lens\Storage\SampleStorageInterface
   *   The storage to use.
   */
  public static function create(): SampleStorageInterface {
    $settings = (array) Settings::get('cache_lens', []);
    $capacity = max(1, (int) ($settings['samples'] ?? 100));
    $ttl = max(60, (int) ($settings['sample_ttl'] ?? 3600));
    $directory = (string) ($settings['storage_directory'] ?? '');

    $file = new FileSampleStorage(
      $directory !== '' ? $directory : self::defaultDirectory(),
      $capacity,
    );

    return match ((string) ($settings['storage'] ?? 'auto')) {
      'file' => $file,
      'apcu' => new ApcuSampleStorage($capacity, $ttl),
      default => self::preferApcu($capacity, $ttl, $file),
    };
  }

  /**
   * Creates every storage a sample of this site could be sitting in.
   *
   * With the default 'auto' setting the answer depends on the process asking:
   * a web request with APCu enabled stores samples there, while a Drush run
   * without apc.enable_cli falls back to files. Discarding samples through the
   * one storage the current process happens to have selected therefore
   * reported success while leaving the samples that mattered untouched.
   *
   * @return \Drupal\cache_lens\Storage\SampleStorageInterface[]
   *   Every storage that could hold a sample of this site.
   */
  public static function createAll(): array {
    $settings = (array) Settings::get('cache_lens', []);
    $capacity = max(1, (int) ($settings['samples'] ?? 100));
    $ttl = max(60, (int) ($settings['sample_ttl'] ?? 3600));
    $directory = (string) ($settings['storage_directory'] ?? '');
    $configured = (string) ($settings['storage'] ?? 'auto');

    $file = new FileSampleStorage(
      $directory !== '' ? $directory : self::defaultDirectory(),
      $capacity,
    );

    return match ($configured) {
      'file' => [$file],
      'apcu' => [new ApcuSampleStorage($capacity, $ttl)],
      default => [new ApcuSampleStorage($capacity, $ttl), $file],
    };
  }

  /**
   * Picks APCu when it is actually enabled.
   *
   * @param int $capacity
   *   How many samples to keep.
   * @param int $ttl
   *   How long a sample survives.
   * @param \Drupal\cache_lens\Storage\SampleStorageInterface $fallback
   *   The storage to use when APCu is unavailable.
   *
   * @return \Drupal\cache_lens\Storage\SampleStorageInterface
   *   The selected storage.
   */
  private static function preferApcu(int $capacity, int $ttl, SampleStorageInterface $fallback): SampleStorageInterface {
    $apcu = new ApcuSampleStorage($capacity, $ttl);
    return $apcu->isAvailable() ? $apcu : $fallback;
  }

  /**
   * Builds a per site default directory under the system temporary path.
   *
   * @return string
   *   An absolute directory path.
   */
  private static function defaultDirectory(): string {
    // Keyed by the site's salt so two sites sharing a host never read each
    // other's samples.
    $salt = substr(hash('sha256', (string) Settings::get('hash_salt', __DIR__)), 0, 12);
    return sys_get_temp_dir() . '/cache-lens-' . $salt;
  }

}
