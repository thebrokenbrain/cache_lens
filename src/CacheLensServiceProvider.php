<?php

declare(strict_types=1);

namespace Drupal\cache_lens;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderInterface;
use Drupal\cache_lens\Cache\InstrumentedCacheFactory;
use Drupal\cache_lens\Cache\InstrumentedCacheTagsChecksum;
use Drupal\cache_lens\Cache\InstrumentedCacheTagsChecksumFactory;
use Drupal\cache_lens\Cache\InstrumentedChainedFastBackendFactory;
use Drupal\cache_lens\Cache\InstrumentedVariationCacheFactory;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Puts the instrumentation in front of the core cache services.
 *
 * Kernel events never see an individual cache operation, so decoration is the
 * only interception point that catches all of them without patching core.
 *
 * Four services are decorated, each by composition against a stable interface:
 * the cache factory for every bin, the chained fast backend factory to tell L1
 * from L2, the variation cache factory to group a render lookup with its
 * redirect chain, and the cache tag checksum provider because tag validation
 * happens inside the operations being timed and would otherwise be charged to
 * the wrong backend.
 *
 * Every decoration is skipped when the service is absent, so the module still
 * installs on a site that has replaced any of them.
 */
final class CacheLensServiceProvider implements ServiceProviderInterface {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    $this->decorateCacheFactory($container);
    $this->decorateChainedFastBackend($container);
    $this->decorateVariationCacheFactory($container);
    $this->decorateCacheTagsChecksum($container);
  }

  /**
   * Wraps every cache bin the site instantiates.
   *
   * @param \Drupal\Core\DependencyInjection\ContainerBuilder $container
   *   The container being built.
   */
  private function decorateCacheFactory(ContainerBuilder $container): void {
    if (!$container->hasDefinition('cache_factory')) {
      return;
    }

    $definition = new Definition(InstrumentedCacheFactory::class, [
      new Reference('cache_lens.cache_factory.inner'),
      new Reference('cache_lens.sampler'),
      new Reference('cache_lens.recorder'),
    ]);
    $definition->setDecoratedService('cache_factory', 'cache_lens.cache_factory.inner');
    $definition->setPublic(TRUE);

    $container->setDefinition('cache_lens.cache_factory', $definition);
  }

  /**
   * Splits chained bins into their L1 and L2 tiers.
   *
   * @param \Drupal\Core\DependencyInjection\ContainerBuilder $container
   *   The container being built.
   */
  private function decorateChainedFastBackend(ContainerBuilder $container): void {
    if (!$container->hasDefinition('cache.backend.chainedfast')) {
      return;
    }

    $definition = new Definition(InstrumentedChainedFastBackendFactory::class, [
      new Reference('cache_lens.chainedfast.inner'),
      new Reference('cache_lens.sampler'),
      new Reference('cache_lens.recorder'),
    ]);
    $definition->setDecoratedService('cache.backend.chainedfast', 'cache_lens.chainedfast.inner');
    $definition->setPublic(TRUE);

    $container->setDefinition('cache_lens.chainedfast', $definition);
  }

  /**
   * Groups render cache lookups with the redirect chain they walk.
   *
   * @param \Drupal\Core\DependencyInjection\ContainerBuilder $container
   *   The container being built.
   */
  private function decorateVariationCacheFactory(ContainerBuilder $container): void {
    // Absent before Drupal 10.2, where the render cache still went straight to
    // the cache factory.
    if (!$container->hasDefinition('variation_cache_factory')) {
      return;
    }

    $definition = new Definition(InstrumentedVariationCacheFactory::class, [
      new Reference('cache_lens.variation_cache_factory.inner'),
      new Reference('cache_lens.sampler'),
      new Reference('cache_lens.recorder'),
    ]);
    $definition->setDecoratedService('variation_cache_factory', 'cache_lens.variation_cache_factory.inner');
    $definition->setPublic(TRUE);

    $container->setDefinition('cache_lens.variation_cache_factory', $definition);
  }

  /**
   * Measures cache tag validation separately from the bins.
   *
   * @param \Drupal\Core\DependencyInjection\ContainerBuilder $container
   *   The container being built.
   */
  private function decorateCacheTagsChecksum(ContainerBuilder $container): void {
    if (!$container->hasDefinition('cache_tags.invalidator.checksum')) {
      return;
    }

    // Which decorator to use is decided when the service is built, not now.
    // On Drupal 10 the redis module polyfills the preload interface with a
    // class_alias that only runs once its own checksum class has been loaded,
    // so asking here records whichever answer happened to be true while the
    // container was being compiled — and can bake in a class that is fatal to
    // load later.
    //
    // @see \Drupal\cache_lens\Cache\InstrumentedCacheTagsChecksumFactory
    $definition = new Definition(InstrumentedCacheTagsChecksum::class, [
      new Reference('cache_lens.cache_tags_checksum.inner'),
      new Reference('cache_lens.recorder'),
    ]);
    $definition->setFactory([InstrumentedCacheTagsChecksumFactory::class, 'create']);
    $definition->setDecoratedService('cache_tags.invalidator.checksum', 'cache_lens.cache_tags_checksum.inner');
    $definition->setPublic(TRUE);

    $container->setDefinition('cache_lens.cache_tags_checksum', $definition);
  }

}
