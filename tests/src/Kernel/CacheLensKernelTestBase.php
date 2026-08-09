<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Kernel;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheFactory;
use Drupal\Core\Cache\MemoryBackendFactory;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Site\Settings;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\cache_lens\Support\ArrayBackendFactory;
use Drupal\Tests\cache_lens\Support\MemorySampleStorage;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Base class for kernel tests that need a cache stack worth measuring.
 *
 * Three things have to be arranged before any assertion about the
 * instrumentation means anything.
 *
 * The first is the cache factory itself. On Drupal 10, KernelTestBase replaces
 * the whole cache_factory service with MemoryBackendFactory, so every bin comes
 * back as a MemoryBackend no matter what settings.php says. The module
 * deliberately leaves memory backends unwrapped, which would make a decoration
 * test pass without decorating anything and a kill switch test pass without a
 * kill switch. The real CacheFactory is therefore put back when the parent has
 * taken it away.
 *
 * The second is the bins. Restoring the real factory would send the chained
 * bins to the database, whose cache tables a kernel test never installs, so
 * every bin is pinned to the memory backend through settings, which outrank
 * the per bin defaults on both core branches. That reproduces what the parent
 * arranged, at a precedence the test controls.
 *
 * The third is one bin that is not a memory backend, because that is the only
 * kind the module has anything to say about.
 *
 * @see \Drupal\KernelTests\KernelTestBase::register()
 */
abstract class CacheLensKernelTestBase extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['cache_lens'];

  /**
   * The bin pointed at a backend the instrumentation actually wraps.
   */
  protected const TEST_BIN = 'cache_lens_test';

  /**
   * The service name of the backend factory serving that bin.
   */
  protected const TEST_BACKEND_SERVICE = 'cache.backend.cache_lens_test';

  /**
   * Returns the value of $settings['cache_lens'] for this test.
   *
   * @return array|null
   *   The module settings, or NULL to leave the setting absent entirely, which
   *   is how a production site that never opted in is configured.
   */
  protected function lensSettings(): ?array {
    return [
      'enabled' => TRUE,
      'sample_rate' => 1,
      // Kernel tests run under the CLI SAPI, which the sampler skips unless it
      // is told otherwise.
      'cli' => TRUE,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);

    $container->register(self::TEST_BACKEND_SERVICE, ArrayBackendFactory::class);

    // A bin of its own, so the cache tag invalidator collects it by tag exactly
    // as it collects the bins core ships.
    $container->register('cache.' . self::TEST_BIN, CacheBackendInterface::class)
      ->setFactory([new Reference('cache_factory'), 'get'])
      ->addArgument(self::TEST_BIN)
      ->addTag('cache.bin');

    // Samples must not outlive the test, which rules out both APCu and the
    // system temporary directory.
    $container->register('cache_lens.storage', MemorySampleStorage::class);

    $this->restoreRealCacheFactory($container);
    $this->pinCacheBins($container);

    $settings = $this->lensSettings();
    if ($settings !== NULL) {
      $this->setSetting('cache_lens', $settings);
    }
  }

  /**
   * Returns the instrumented bin, however the factory chose to build it.
   *
   * @return \Drupal\Core\Cache\CacheBackendInterface
   *   The backend serving the test bin.
   */
  protected function binUnderTest(): CacheBackendInterface {
    return $this->container->get('cache_factory')->get(self::TEST_BIN);
  }

  /**
   * Puts the real cache factory back when the parent has replaced it.
   *
   * @param \Drupal\Core\DependencyInjection\ContainerBuilder $container
   *   The container being built.
   */
  private function restoreRealCacheFactory(ContainerBuilder $container): void {
    if (!$container->hasDefinition('cache_factory')) {
      return;
    }
    if ($container->getDefinition('cache_factory')->getClass() !== MemoryBackendFactory::class) {
      return;
    }

    $container->register('cache_factory', CacheFactory::class)
      ->setArguments([
        new Reference('settings'),
        '%cache_default_bin_backends%',
        '%memory_cache_default_bin_backends%',
      ])
      ->addMethodCall('setContainer', [new Reference('service_container')]);
  }

  /**
   * Sends every bin to memory, except the one this suite measures.
   *
   * @param \Drupal\Core\DependencyInjection\ContainerBuilder $container
   *   The container being built.
   */
  private function pinCacheBins(ContainerBuilder $container): void {
    $bins = [];
    foreach (array_keys($container->findTaggedServiceIds('cache.bin')) as $id) {
      $bins[substr($id, strpos($id, '.') + 1)] = 'cache.backend.memory';
    }
    $bins[self::TEST_BIN] = self::TEST_BACKEND_SERVICE;

    $cache = (array) Settings::get('cache', []);
    $cache['default'] = 'cache.backend.memory';
    $cache['bins'] = $bins;

    $this->setSetting('cache', $cache);
  }

}
