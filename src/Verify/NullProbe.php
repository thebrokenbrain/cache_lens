<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Verify;

/**
 * The probe used when there is no server that can be asked.
 */
final class NullProbe implements VerificationProbeInterface {

  /**
   * {@inheritdoc}
   */
  public function isAvailable(): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function snapshot(): ?array {
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function describe(): string {
    return '';
  }

}
