<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Support;

/**
 * Declares stand-ins for the contributed backends the profile table names.
 *
 * The stubs live outside the test namespace, so the PSR-4 autoloader a Drupal
 * test run installs will never find them. Loading them explicitly is therefore
 * deliberate rather than an oversight: it keeps a class named after a
 * contributed module out of the autoloader of every other test, and it lets a
 * site that actually has redis or memcache installed keep the real classes.
 */
final class ContribBackends {

  /**
   * The stub classes, mapped to the file each one is declared in.
   */
  private const STUBS = [
    'Drupal\redis\Cache\PhpRedis' => 'PhpRedis',
    'Drupal\redis\Cache\Predis' => 'Predis',
    'Drupal\redis\Cache\Relay' => 'Relay',
    'Drupal\memcache\MemcacheBackend' => 'MemcacheBackend',
  ];

  /**
   * Makes every contributed backend class in the profile table available.
   */
  public static function declareAll(): void {
    foreach (self::STUBS as $class => $file) {
      // class_exists() runs the autoloader, so an installed contrib module
      // wins and its real class is the one that gets measured.
      if (!class_exists($class)) {
        require_once __DIR__ . '/Contrib/' . $file . '.php';
      }
    }
  }

}
