<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Sampler;

/**
 * Decides whether the current request is instrumented.
 *
 * Implementations must be usable before the service container is available,
 * because cache bins are instantiated very early during bootstrap.
 */
interface SamplerInterface {

  /**
   * Determines whether the current request must be instrumented.
   *
   * The decision is taken once and memoised for the remainder of the request,
   * so that every cache bin sees a consistent answer.
   *
   * @return bool
   *   TRUE when the request is sampled.
   */
  public function isActive(): bool;

}
