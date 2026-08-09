<?php

declare(strict_types=1);

namespace Drupal\redis\Cache;

use Drupal\Tests\cache_lens\Support\ArrayBackend;

/**
 * Stands in for the redis module's Predis backend.
 *
 * @see \Drupal\redis\Cache\PhpRedis
 */
class Predis extends ArrayBackend {

}
