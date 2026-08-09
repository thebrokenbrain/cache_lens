<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Support;

use Drupal\Core\Cache\CacheFactoryInterface;

/**
 * Hands out one ArrayBackend per bin.
 *
 * Registered as a cache backend service so a kernel test can point a single bin
 * at a backend the instrumentation actually wraps, without disturbing the
 * memory bins the rest of the test site runs on.
 */
final class ArrayBackendFactory implements CacheFactoryInterface {

  /**
   * The backends built so far, keyed by bin.
   *
   * @var array<string, \Drupal\Tests\cache_lens\Support\ArrayBackend>
   */
  private array $bins = [];

  /**
   * {@inheritdoc}
   */
  public function get($bin) {
    return $this->bins[(string) $bin] ??= new ArrayBackend();
  }

}
