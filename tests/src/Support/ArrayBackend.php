<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Support;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;

/**
 * A fully working cache backend that the instrumentation cannot recognise.
 *
 * The module deliberately leaves the local backends core ships alone, so a test
 * that needs to observe a bin being wrapped cannot use MemoryBackend. This
 * class behaves like one but shares no ancestry with it, which is what makes
 * the profiler treat it as a real, unclassified backend.
 *
 * It also implements CacheTagsInvalidatorInterface, because the invariant that
 * a wrapped bin keeps receiving tag invalidations can only be observed against
 * a backend that would receive them unwrapped.
 */
class ArrayBackend implements CacheBackendInterface, CacheTagsInvalidatorInterface {

  /**
   * The stored items, keyed by cache ID.
   *
   * @var array<string, \stdClass>
   */
  private array $items = [];

  /**
   * Every tag set this backend was asked to invalidate, in order.
   *
   * @var array<int, array<int, string>>
   */
  private array $invalidatedTags = [];

  /**
   * The reference time, frozen so expiry comparisons are deterministic.
   */
  private readonly int $requestTime;

  /**
   * Constructs an ArrayBackend.
   */
  public function __construct() {
    $this->requestTime = time();
  }

  /**
   * Returns the tag sets this backend was asked to invalidate.
   *
   * @return array<int, array<int, string>>
   *   One entry per invalidateTags() call, in call order.
   */
  public function getInvalidatedTags(): array {
    return $this->invalidatedTags;
  }

  /**
   * {@inheritdoc}
   */
  public function get($cid, $allow_invalid = FALSE) {
    $cids = [$cid];
    $items = $this->getMultiple($cids, $allow_invalid);
    return $items[$cid] ?? FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function getMultiple(&$cids, $allow_invalid = FALSE) {
    $items = [];
    foreach ($cids as $key => $cid) {
      if (!isset($this->items[$cid])) {
        continue;
      }
      $item = $this->prepareItem($this->items[$cid], (bool) $allow_invalid);
      if ($item === FALSE) {
        continue;
      }
      $items[$cid] = $item;
      unset($cids[$key]);
    }
    return $items;
  }

  /**
   * {@inheritdoc}
   */
  public function set($cid, $data, $expire = Cache::PERMANENT, array $tags = []) {
    $this->items[$cid] = (object) [
      'cid' => $cid,
      'data' => $data,
      'created' => (float) $this->requestTime,
      'expire' => $expire,
      'tags' => array_values(array_unique($tags)),
      'valid' => TRUE,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function setMultiple(array $items) {
    foreach ($items as $cid => $item) {
      $this->set(
        $cid,
        $item['data'],
        $item['expire'] ?? Cache::PERMANENT,
        $item['tags'] ?? [],
      );
    }
  }

  /**
   * {@inheritdoc}
   */
  public function delete($cid) {
    unset($this->items[$cid]);
  }

  /**
   * {@inheritdoc}
   */
  public function deleteMultiple(array $cids) {
    foreach ($cids as $cid) {
      unset($this->items[$cid]);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function deleteAll() {
    $this->items = [];
  }

  /**
   * {@inheritdoc}
   */
  public function invalidate($cid) {
    $this->invalidateMultiple([$cid]);
  }

  /**
   * {@inheritdoc}
   */
  public function invalidateMultiple(array $cids) {
    foreach ($cids as $cid) {
      if (isset($this->items[$cid])) {
        $this->items[$cid]->expire = $this->requestTime - 1;
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function invalidateAll() {
    $this->invalidateMultiple(array_keys($this->items));
  }

  /**
   * {@inheritdoc}
   */
  public function garbageCollection() {
    foreach ($this->items as $cid => $item) {
      if ($item->expire !== Cache::PERMANENT && $item->expire < $this->requestTime) {
        unset($this->items[$cid]);
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function removeBin() {
    $this->items = [];
  }

  /**
   * {@inheritdoc}
   */
  public function invalidateTags(array $tags) {
    $this->invalidatedTags[] = array_values($tags);

    foreach ($this->items as $cid => $item) {
      if (array_intersect($tags, $item->tags) !== []) {
        $this->invalidateMultiple([$cid]);
      }
    }
  }

  /**
   * Applies the validity rules core expects of a returned item.
   *
   * @param \stdClass $item
   *   The stored item.
   * @param bool $allow_invalid
   *   Whether an expired or invalidated item may still be returned.
   *
   * @return \stdClass|false
   *   The item to hand back, or FALSE when it must not be returned.
   */
  private function prepareItem(\stdClass $item, bool $allow_invalid): \stdClass|false {
    $prepared = clone $item;
    $prepared->valid = $prepared->expire === Cache::PERMANENT || $prepared->expire >= $this->requestTime;

    if (!$allow_invalid && !$prepared->valid) {
      return FALSE;
    }

    return $prepared;
  }

}
