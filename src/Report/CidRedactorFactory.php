<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Report;

use Drupal\Core\Site\Settings;

/**
 * Builds the cache ID redactor from settings.php.
 */
final class CidRedactorFactory {

  /**
   * Creates the redactor.
   *
   * @return \Drupal\cache_lens\Report\CidRedactor
   *   The configured redactor. Redaction is on unless explicitly disabled.
   */
  public static function create(): CidRedactor {
    $settings = (array) Settings::get('cache_lens', []);

    return new CidRedactor(
      !isset($settings['redact']) || (bool) $settings['redact'],
      array_values((array) ($settings['redact_contexts'] ?? [])),
    );
  }

}
