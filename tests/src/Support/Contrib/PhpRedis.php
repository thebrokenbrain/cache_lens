<?php

declare(strict_types=1);

namespace Drupal\redis\Cache;

use Drupal\Tests\cache_lens\Support\ArrayBackend;

/**
 * Stands in for the redis module's phpredis backend.
 *
 * The profile matches concrete class names against a table read from the
 * contrib source, so the only way to exercise an entry of that table is to
 * present a backend whose class name really is the one in it. The redis module
 * is not a dependency of this one and must not become one just to be measured,
 * so the class is declared here instead, guarded by a class_exists() check at
 * the point of loading so that a site which does have redis installed keeps
 * using the real thing.
 *
 * The behaviour of the stub is irrelevant: only its name is under test.
 *
 * @see \Drupal\cache_lens\Cache\BackendProfile
 * @see \Drupal\Tests\cache_lens\Support\ContribBackends
 */
class PhpRedis extends ArrayBackend {

}
