<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Sampler;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Says, in one place, what the sampling settings actually do.
 *
 * Three screens answer this question — the module status page, the
 * configuration audit and the site status report — and each of them used to
 * work it out again. They disagreed, and they disagreed in the worst possible
 * direction: a sample rate of zero means "never sample by rate", but two of the
 * three ran it through max(1, $rate) first and announced that every single
 * request was being measured. That is the configuration the README recommends
 * for profiling one request with a token, so following the documentation
 * produced a status page that contradicted itself.
 *
 * Deriving the answer once removes the possibility of them ever disagreeing
 * again.
 */
final class SamplingState {

  use StringTranslationTrait;

  /**
   * Sampling is off entirely; no bin is wrapped.
   */
  public const OFF = 'off';

  /**
   * Every request that passes the filters is measured.
   */
  public const EVERY = 'every';

  /**
   * One request in N is measured.
   */
  public const RATE = 'rate';

  /**
   * Only requests carrying the token are measured.
   */
  public const TOKEN_ONLY = 'token_only';

  /**
   * Sampling is on but nothing selects a request, so nothing is measured.
   */
  public const NOTHING = 'nothing';

  /**
   * Constructs a SamplingState.
   *
   * @param string $state
   *   One of the state constants.
   * @param int $rate
   *   The configured sample rate, as written in settings.php.
   */
  private function __construct(
    public readonly string $state,
    public readonly int $rate,
  ) {}

  /**
   * Classifies the raw settings array.
   *
   * The order mirrors SettingsSampler::decide() exactly, including the fact
   * that a token is honoured before the rate is even read.
   *
   * @param array $settings
   *   The raw $settings['cache_lens'] array.
   *
   * @return self
   *   What those settings really do.
   *
   * @see \Drupal\cache_lens\Sampler\SettingsSampler::decide()
   */
  public static function fromSettings(array $settings): self {
    if (empty($settings['enabled'])) {
      return new self(self::OFF, 0);
    }

    $rate = (int) ($settings['sample_rate'] ?? 0);
    $hasToken = (string) ($settings['token'] ?? '') !== '';

    if ($rate === 1) {
      return new self(self::EVERY, 1);
    }
    if ($rate > 1) {
      return new self(self::RATE, $rate);
    }

    return new self($hasToken ? self::TOKEN_ONLY : self::NOTHING, $rate);
  }

  /**
   * Whether any request at all can be sampled.
   *
   * @return bool
   *   FALSE when the settings select nothing, whatever else they say.
   */
  public function samplesAnything(): bool {
    return $this->state !== self::OFF && $this->state !== self::NOTHING;
  }

  /**
   * Whether the settings promise something they cannot deliver.
   *
   * @return bool
   *   TRUE when sampling is on but no request will ever be selected.
   */
  public function isMisconfigured(): bool {
    return $this->state === self::NOTHING;
  }

  /**
   * A short label for a status table.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   The label.
   */
  public function label(): TranslatableMarkup {
    return match ($this->state) {
      self::OFF => $this->t('Off'),
      self::EVERY => $this->t('Every request'),
      self::RATE => $this->t('1 in @rate', ['@rate' => $this->rate]),
      self::TOKEN_ONLY => $this->t('Only requests carrying the token'),
      default => $this->t('Nothing is sampled'),
    };
  }

  /**
   * A sentence explaining what that means and what to do about it.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   The explanation.
   */
  public function describe(): TranslatableMarkup {
    return match ($this->state) {
      self::OFF => $this->t("No cache bin is wrapped and no sample is taken. Sampling is driven from settings.php rather than from configuration, because the decision has to be available before the service container exists. Add \$settings['cache_lens']['enabled'] = TRUE; together with a sample_rate to start collecting. The cache configuration audit works without sampling."),
      self::EVERY => $this->t('Every request that passes the path, CLI and authentication filters is instrumented. That is the right setting on a development or staging site. On a production site, raise sample_rate so that only a fraction of the traffic pays for the wrapping.'),
      self::RATE => $this->t('Sampled requests are handed wrapped cache backends and measured. Every other request is handed the real backends untouched.'),
      self::TOKEN_ONLY => $this->t('sample_rate is not set, so ordinary traffic is never measured. Only requests carrying the configured token in the X-Cache-Lens header or the cache_lens cookie are sampled.'),
      default => $this->t('Sampling is enabled but sample_rate is 0 and no token is configured, so no request will ever be measured. Set sample_rate to sample traffic, or set token to profile individual requests on demand.'),
    };
  }

}
