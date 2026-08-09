<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Support\Redis;

use Drupal\Tests\cache_lens\Support\ArrayBackend;

/**
 * A backend that looks like Redis and is nothing of the sort.
 *
 * The profile used to recognise a remote backend by the namespace it lived in,
 * which this class satisfies without sharing a single line with the redis
 * module. It is kept precisely for that: to hold the profile to matching whole
 * class names, because a namespace says nothing about whether an operation
 * pipelines, and a wrong answer there is wrong by a factor of the batch size.
 *
 * @see \Drupal\Tests\cache_lens\Unit\BackendProfileTest::testNamespacesAreNotEvidenceOfBatching()
 */
final class RedisBackendStub extends ArrayBackend {

}
