<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Support\Memcache;

use Drupal\Tests\cache_lens\Support\ArrayBackend;

/**
 * A backend that looks like Memcache and is nothing of the sort.
 *
 * @see \Drupal\Tests\cache_lens\Support\Redis\RedisBackendStub
 */
final class MemcacheBackendStub extends ArrayBackend {

}
