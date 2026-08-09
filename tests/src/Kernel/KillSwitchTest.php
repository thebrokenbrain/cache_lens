<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Kernel;

use Drupal\Tests\cache_lens\Support\ArrayBackend;
use Drupal\cache_lens\Cache\InstrumentedBackend;
use Drupal\cache_lens\Cache\InstrumentedCacheFactory;
use Drupal\cache_lens\Cache\InstrumentedCacheTagsChecksum;
use Drupal\cache_lens\Cache\InstrumentedVariationCache;
use Drupal\cache_lens\Recorder\NullRecorder;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that an unconfigured site pays nothing for having the module enabled.
 *
 * The module is installed on production sites and asked to stay out of the way
 * until somebody wants an answer from it. Absence of $settings['cache_lens'] is
 * the kill switch, and it has to be complete: not a wrapper that decides to do
 * nothing on each call, but no wrapper at all, so there is nothing to decide.
 *
 * The decorating services are still in the container, because decoration is a
 * compile time arrangement and cannot be conditional on a request. What changes
 * is that they hand back exactly what core built.
 *
 * @group cache_lens
 */
#[RunTestsInSeparateProcesses]
final class KillSwitchTest extends CacheLensKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function lensSettings(): ?array {
    // Precisely the state of a site that installed the module and stopped
    // there.
    return NULL;
  }

  /**
   * Nothing sampled means nothing wrapped.
   */
  public function testTheBinIsHandedBackUnwrapped(): void {
    $bin = $this->binUnderTest();

    $this->assertNotInstanceOf(InstrumentedBackend::class, $bin);
    $this->assertInstanceOf(ArrayBackend::class, $bin);
  }

  /**
   * The bin service core collects is the bare backend too.
   */
  public function testTheContainerBinIsUnwrapped(): void {
    $this->assertInstanceOf(
      ArrayBackend::class,
      $this->container->get('cache.' . self::TEST_BIN),
    );
  }

  /**
   * The sampler says no, and says so before anything else is built.
   */
  public function testTheSamplerIsInactive(): void {
    $this->assertFalse($this->container->get('cache_lens.sampler')->isActive());
  }

  /**
   * The recorder handed to every decorator has empty method bodies.
   */
  public function testTheRecorderIsInert(): void {
    $recorder = $this->container->get('cache_lens.recorder');

    $this->assertInstanceOf(NullRecorder::class, $recorder);
    $this->assertFalse($recorder->isCollecting());
    $this->assertSame([], $recorder->drain());
  }

  /**
   * The variation cache is handed back exactly as core built it.
   */
  public function testTheVariationCacheIsUnwrapped(): void {
    $cache = $this->container->get('variation_cache_factory')->get(self::TEST_BIN);

    $this->assertNotInstanceOf(InstrumentedVariationCache::class, $cache);
  }

  /**
   * Decoration is still in place; it simply has nothing to say.
   *
   * This is the difference between the module being off and the module being
   * broken, and it is worth asserting because a test that only checked the
   * unwrapped bin would pass just as well if the service provider had failed
   * to register anything at all.
   */
  public function testTheFactoryIsStillDecorated(): void {
    $this->assertInstanceOf(
      InstrumentedCacheFactory::class,
      $this->container->get('cache_factory'),
    );
  }

  /**
   * The checksum decorator forwards faithfully whether sampling or not.
   *
   * It is the one decorator that does not consult the sampler, because tag
   * validation is aggregated rather than buffered per operation, so its
   * correctness matters on every request of every site.
   */
  public function testCacheTagValidationIsUnaffected(): void {
    $checksum = $this->container->get('cache_tags.invalidator.checksum');
    $this->assertInstanceOf(InstrumentedCacheTagsChecksum::class, $checksum);

    $current = $checksum->getCurrentChecksum(['cache_lens_test:1']);
    $this->assertTrue($checksum->isValid($current, ['cache_lens_test:1']));

    $this->container->get('cache_tags.invalidator')->invalidateTags(['cache_lens_test:1']);

    $this->assertFalse($checksum->isValid($current, ['cache_lens_test:1']));
  }

  /**
   * A bin nobody wrapped still works, which is the only thing that matters.
   */
  public function testTheUnwrappedBinStillCaches(): void {
    $bin = $this->binUnderTest();

    $bin->set('plain', 'value');
    $item = $bin->get('plain');

    $this->assertNotFalse($item);
    $this->assertSame('value', $item->data);
  }

}
