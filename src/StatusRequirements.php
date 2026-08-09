<?php

declare(strict_types=1);

namespace Drupal\cache_lens;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\cache_lens\Sampler\SamplingState;
use Drupal\cache_lens\Storage\ApcuSampleStorage;
use Drupal\cache_lens\Storage\SampleStorageInterface;

/**
 * Builds the rows Cache Lens contributes to the site status report.
 *
 * The rows live here rather than in cache_lens.install because Drupal changed
 * how a module is asked for them, and the two mechanisms have to produce the
 * same answer. Drupal 11.3 replaced hook_requirements() with an OOP
 * hook_runtime_requirements() and made the LegacyRequirementsHook attribute
 * *prevent* the procedural function from running, rather than merely silence a
 * deprecation notice. A module that carried the attribute without also
 * providing the replacement therefore vanished from the status report on the
 * newer branch: not deprecated, simply absent.
 *
 * Both entry points delegate here, so there is one implementation and no
 * opportunity for the two branches to drift.
 */
final class StatusRequirements {

  use StringTranslationTrait;

  /**
   * Builds every runtime requirement row.
   *
   * @return array
   *   Requirement rows, keyed as the status report expects.
   */
  public function build(): array {
    $settings = (array) Settings::get('cache_lens', []);

    $requirements = [
      'cache_lens_sampling' => $this->sampling($settings),
      'cache_lens_storage' => $this->storage($settings),
    ];

    $apcu = $this->apcu($settings);
    if ($apcu !== NULL) {
      $requirements['cache_lens_apcu'] = $apcu;
    }

    return $requirements;
  }

  /**
   * Reports whether requests are being sampled, and at which rate.
   *
   * @param array $settings
   *   The raw $settings['cache_lens'] array.
   *
   * @return array
   *   One status report requirement.
   */
  private function sampling(array $settings): array {
    $state = SamplingState::fromSettings($settings);

    // Off is a choice and reads as information; a rate that samples everything
    // is fine in development and worth flagging in production; and settings
    // that promise sampling while selecting nothing are the one case a reader
    // needs to be warned about, because the symptom is an empty report.
    $severity = match ($state->state) {
      SamplingState::OFF => 'info',
      SamplingState::EVERY => 'warning',
      SamplingState::RATE => 'ok',
      SamplingState::TOKEN_ONLY => 'info',
      default => 'warning',
    };

    return [
      'title' => $this->t('Cache Lens sampling'),
      'value' => $state->label(),
      'severity' => self::severity($severity),
      'description' => $state->describe(),
    ];
  }

  /**
   * Reports which sample storage is in use and whether it can be written to.
   *
   * @param array $settings
   *   The raw $settings['cache_lens'] array.
   *
   * @return array
   *   One status report requirement.
   */
  private function storage(array $settings): array {
    $title = $this->t('Cache Lens sample storage');
    $enabled = !empty($settings['enabled']);

    try {
      $storage = \Drupal::service('cache_lens.storage');
    }
    catch (\Throwable $e) {
      return [
        'title' => $title,
        'value' => $this->t('Could not be built'),
        'severity' => self::severity($enabled ? 'error' : 'warning'),
        'description' => $this->t('The sample storage service could not be created: @message', ['@message' => $e->getMessage()]),
      ];
    }

    if (!$storage instanceof SampleStorageInterface) {
      return [
        'title' => $title,
        'value' => $this->t('Replaced'),
        'severity' => self::severity('warning'),
        'description' => $this->t('The cache_lens.storage service has been replaced by @class, which does not implement the sample storage interface.', ['@class' => get_debug_type($storage)]),
      ];
    }

    $available = $storage->isAvailable();
    $requested = (string) ($settings['storage'] ?? 'auto');
    $capacity = max(1, (int) ($settings['samples'] ?? 100));

    if ($storage instanceof ApcuSampleStorage) {
      $description = $this->t('Up to @capacity samples are kept for @ttl seconds in the APCu of the container that recorded them. Behind a load balancer the report only lists the samples of whichever container served this request; use file storage on a shared volume, or profile against a single container, to see all of them.', [
        '@capacity' => $capacity,
        '@ttl' => max(60, (int) ($settings['sample_ttl'] ?? 3600)),
      ]);
    }
    elseif ($requested === 'auto') {
      $description = $this->t('APCu is not enabled in this process, so the automatic choice fell back to files. Up to @capacity samples are kept and the oldest are pruned beyond that. The directory must be writable by every container that records samples and must not be served by the web server.', ['@capacity' => $capacity]);
    }
    else {
      $description = $this->t('Up to @capacity samples are kept and the oldest are pruned beyond that. The directory must be writable by every container that records samples and must not be served by the web server.', ['@capacity' => $capacity]);
    }

    if (!$available) {
      // A sampled request pays the full cost of the instrumentation, so storage
      // it cannot write to means the site is being taxed for nothing.
      $description = $this->t('@description The storage reports that it cannot be written to, so every sample collected is discarded.', [
        '@description' => $description,
      ]);
    }

    return [
      'title' => $title,
      'value' => $storage->describe(),
      'severity' => self::severity(match (TRUE) {
        !$available && $enabled => 'error',
        !$available => 'warning',
        $enabled => 'ok',
        default => 'info',
      }),
      'description' => $description,
    ];
  }

  /**
   * Warns when APCu storage was pinned but APCu is unavailable.
   *
   * @param array $settings
   *   The raw $settings['cache_lens'] array.
   *
   * @return array|null
   *   One status report requirement, or NULL when there is nothing to report.
   */
  private function apcu(array $settings): ?array {
    if ((string) ($settings['storage'] ?? 'auto') !== 'apcu') {
      return NULL;
    }

    if (\function_exists('apcu_enabled') && apcu_enabled()) {
      return NULL;
    }

    return [
      'title' => $this->t('Cache Lens APCu storage'),
      'value' => $this->t('Requested but unavailable'),
      'severity' => self::severity('warning'),
      'description' => $this->t("Storage is pinned to 'apcu', which skips the fallback that 'auto' would have applied, but APCu is not enabled in this process. Samples are written into nothing and the report stays empty. Remove the setting to fall back to file storage, or enable the extension: apc.enabled for web requests, and apc.enable_cli as well when sampling Drush."),
    ];
  }

  /**
   * Expresses a requirement severity in the form this core version expects.
   *
   * Drupal 11.2 replaced the integer constants with an enum and warns when a
   * requirement still carries an integer, while the enum does not exist at all
   * on Drupal 10.
   *
   * @param string $level
   *   One of "info", "ok", "warning" or "error".
   *
   * @return mixed
   *   The enum case when core provides it, the legacy integer constant
   *   otherwise. The return type is left open because the enum class does not
   *   exist on Drupal 10, and naming it in the signature would make this file
   *   unloadable there.
   */
  public static function severity(string $level) {
    if (enum_exists(RequirementSeverity::class)) {
      return match ($level) {
        'ok' => RequirementSeverity::OK,
        'warning' => RequirementSeverity::Warning,
        'error' => RequirementSeverity::Error,
        default => RequirementSeverity::Info,
      };
    }

    return match ($level) {
      'ok' => REQUIREMENT_OK,
      'warning' => REQUIREMENT_WARNING,
      'error' => REQUIREMENT_ERROR,
      default => REQUIREMENT_INFO,
    };
  }

}
