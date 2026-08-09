<?php

declare(strict_types=1);

namespace Drupal\memcache;

use Drupal\Tests\cache_lens\Support\ArrayBackend;

/**
 * Stands in for the memcache module's backend.
 *
 * @see \Drupal\redis\Cache\PhpRedis
 */
class MemcacheBackend extends ArrayBackend {

}
