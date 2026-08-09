<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Recorder;

use Drupal\Core\Site\Settings;
use Drupal\cache_lens\Sampler\SamplerInterface;
use Drupal\cache_lens\Verify\NullProbe;
use Drupal\cache_lens\Verify\RedisCommandProbe;

/**
 * Builds the recorder that matches the sampling decision.
 *
 * On an unsampled request every consumer still receives a recorder, so no call
 * site has to null check, but the one it receives has empty method bodies.
 */
final class RecorderFactory {

  /**
   * Creates the recorder for the current request.
   *
   * @param \Drupal\cache_lens\Sampler\SamplerInterface $sampler
   *   The sampling decision.
   *
   * @return \Drupal\cache_lens\Recorder\RecorderInterface
   *   A collecting recorder when sampled, a no-op recorder otherwise.
   */
  public static function create(SamplerInterface $sampler): RecorderInterface {
    if (!$sampler->isActive()) {
      return new NullRecorder();
    }

    $settings = (array) Settings::get('cache_lens', []);

    // Verification is on unless it is turned off: two extra commands per
    // sampled request buys the only figure in the report that was not derived
    // from a table.
    $verify = !isset($settings['verify']) || (bool) $settings['verify'];

    return new Recorder(
      max(100, (int) ($settings['max_operations'] ?? 5000)),
      max(1, (int) ($settings['failure_threshold'] ?? 25)),
      $verify ? new RedisCommandProbe() : new NullProbe(),
    );
  }

}
