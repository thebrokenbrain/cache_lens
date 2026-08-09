<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Kernel;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheTagsInvalidator;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Tests\cache_lens\Support\ArrayBackend;
use Drupal\cache_lens\Cache\InstrumentedBackend;
use Drupal\cache_lens\Recorder\NullRecorder;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that wrapping a bin does not remove it from tag invalidation.
 *
 * Core decides which bins are told about a cache tag invalidation with a single
 * instanceof check, when the bin is collected into the invalidator. A wrapper
 * that failed that check would be dropped from the list silently: no error, no
 * warning, just a bin that keeps serving content that was invalidated hours
 * ago. Stale configuration and stale access results are among the hardest bugs
 * to trace back to their cause, which is why this small test matters more than
 * it looks.
 *
 * Both halves are asserted. The wrapper has to satisfy the check, and having
 * satisfied it, it has to actually pass the invalidation on.
 *
 * @see \Drupal\Core\Cache\CacheTagsInvalidator::addBin()
 *
 * @group cache_lens
 */
#[RunTestsInSeparateProcesses]
final class CacheTagsForwardingTest extends CacheLensKernelTestBase {

  /**
   * The wrapper answers the instanceof check core collects bins with.
   */
  public function testTheWrapperSatisfiesTheCollectorsCheck(): void {
    $wrapper = new InstrumentedBackend(new ArrayBackend(), 'test', new NullRecorder());

    $this->assertInstanceOf(CacheTagsInvalidatorInterface::class, $wrapper);
    $this->assertInstanceOf(CacheBackendInterface::class, $wrapper);
  }

  /**
   * An invalidation reaches the backend hidden behind the wrapper.
   */
  public function testTagsAreForwardedToTheWrappedBackend(): void {
    $inner = new ArrayBackend();
    $wrapper = new InstrumentedBackend($inner, 'test', new NullRecorder());

    $invalidator = new CacheTagsInvalidator();
    $invalidator->addBin($wrapper);
    $invalidator->invalidateTags(['node:1', 'node_list']);

    $this->assertSame([['node:1', 'node_list']], $inner->getInvalidatedTags());
  }

  /**
   * The instrumented bin the container built is invalidated like any other.
   *
   * The previous assertion proves the wrapper behaves; this one proves the
   * container really did hand the wrapper to the collector, which is where the
   * mistake would actually be made.
   */
  public function testTheContainerBinReceivesInvalidations(): void {
    $bin = $this->container->get('cache.' . self::TEST_BIN);
    $this->assertInstanceOf(InstrumentedBackend::class, $bin);

    $inner = $bin->getInnerBackend();
    $this->assertInstanceOf(ArrayBackend::class, $inner);

    $bin->set('tagged', 'value', Cache::PERMANENT, ['cache_lens_test:1']);
    $this->assertNotFalse($bin->get('tagged'));

    $this->container->get('cache_tags.invalidator')->invalidateTags(['cache_lens_test:1']);

    $this->assertContains(['cache_lens_test:1'], $inner->getInvalidatedTags());
    $this->assertFalse($bin->get('tagged'));
  }

  /**
   * An untagged entry survives an invalidation aimed at something else.
   *
   * Forwarding everything unconditionally would be as wrong as forwarding
   * nothing, only harder to notice.
   */
  public function testUnrelatedEntriesAreNotInvalidated(): void {
    $bin = $this->container->get('cache.' . self::TEST_BIN);

    $bin->set('unrelated', 'value', Cache::PERMANENT, ['cache_lens_test:2']);
    $this->container->get('cache_tags.invalidator')->invalidateTags(['cache_lens_test:1']);

    $this->assertNotFalse($bin->get('unrelated'));
  }

  /**
   * A backend that cannot invalidate tags is not asked to.
   *
   * The wrapper always satisfies the interface, because it cannot know what it
   * will be asked to wrap, so it has to check the backend underneath before
   * forwarding. Calling a method that is not there would be a fatal error on
   * every invalidation of the site.
   */
  public function testTagsAreNotForwardedToBackendsThatCannotHandleThem(): void {
    $inner = $this->createMock(CacheBackendInterface::class);
    $wrapper = new InstrumentedBackend($inner, 'test', new NullRecorder());

    $invalidator = new CacheTagsInvalidator();
    $invalidator->addBin($wrapper);
    $invalidator->invalidateTags(['node:1']);

    // Reaching this line at all is the assertion: the wrapper was collected as
    // an invalidator and declined the call instead of fatally forwarding it.
    $this->assertInstanceOf(CacheTagsInvalidatorInterface::class, $wrapper);
  }

  /**
   * Methods outside the cache interfaces still reach the real backend.
   *
   * Contributed backends add their own methods, and a wrapper that swallowed
   * them would break the module it was measuring.
   */
  public function testUnknownMethodsAreForwarded(): void {
    $inner = new ArrayBackend();
    $wrapper = new InstrumentedBackend($inner, 'test', new NullRecorder());

    $inner->invalidateTags(['direct']);

    $this->assertSame([['direct']], $wrapper->getInvalidatedTags());
  }

}
