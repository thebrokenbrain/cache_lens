<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Sampler;

use Drupal\Core\Site\Settings;

/**
 * Resolves the sampling decision from settings.php only.
 *
 * This class deliberately avoids the service container, configuration, state
 * and the database: bootstrap cache bins are built before any of them exist.
 * Everything it needs comes from $settings and the raw superglobals.
 */
final class SettingsSampler implements SamplerInterface {

  /**
   * Paths that are never instrumented, to avoid measuring the module itself.
   */
  private const SELF_PATHS = [
    '/admin/reports/cache-lens',
    '/admin/config/development/cache-lens',
  ];

  /**
   * The memoised decision, or NULL while undecided.
   */
  private ?bool $active = NULL;

  /**
   * The reason the request was sampled, for display purposes.
   */
  private string $reason = 'not sampled';

  /**
   * Constructs a SettingsSampler.
   *
   * @param array $settings
   *   The raw $settings['cache_lens'] array.
   * @param array $server
   *   The server environment, normally $_SERVER.
   * @param array $cookies
   *   The request cookies, normally $_COOKIE.
   */
  public function __construct(
    private readonly array $settings,
    private readonly array $server,
    private readonly array $cookies,
  ) {}

  /**
   * Creates a sampler from the ambient environment.
   *
   * @return self
   *   A sampler bound to the current request.
   */
  public static function createFromEnvironment(): self {
    // The request stack cannot be used here. Bootstrap cache bins are built
    // while the container is still being assembled, so the sampler has to
    // reach the environment directly or it would have no answer to give when
    // the very first bin asks. The constructor takes both arrays as arguments
    // precisely so that everything below this line stays testable.
    // phpcs:ignore DrupalPractice.Variables.GetRequestData.SuperglobalAccessed
    return new self((array) Settings::get('cache_lens', []), $_SERVER, $_COOKIE);
  }

  /**
   * {@inheritdoc}
   */
  public function isActive(): bool {
    return $this->active ??= $this->decide();
  }

  /**
   * Returns why the current request was or was not sampled.
   *
   * @return string
   *   A short human readable reason.
   */
  public function getReason(): string {
    // Force the decision so the reason is populated.
    $this->isActive();
    return $this->reason;
  }

  /**
   * Computes the sampling decision exactly once.
   *
   * @return bool
   *   TRUE when the request must be instrumented.
   */
  private function decide(): bool {
    if (empty($this->settings['enabled'])) {
      return FALSE;
    }

    $uri = (string) ($this->server['REQUEST_URI'] ?? '');
    $path = (string) parse_url($uri, PHP_URL_PATH);

    // Never measure the module measuring itself. Matched anywhere in the path
    // rather than at the start, because a multilingual site serves these pages
    // under a language prefix — /es/admin/reports/cache-lens — and a prefix
    // check silently lets the report measure itself, which then shows up in
    // its own figures.
    foreach (self::SELF_PATHS as $self) {
      if (str_contains($path, $self)) {
        return FALSE;
      }
    }

    // An explicit token always wins, so a developer can profile one request
    // without waiting for the sample rate to hit.
    $token = (string) ($this->settings['token'] ?? '');
    if ($token !== '' && $this->hasValidToken($token)) {
      $this->reason = 'token';
      return TRUE;
    }

    if (PHP_SAPI === 'cli' && empty($this->settings['cli'])) {
      return FALSE;
    }

    if (!empty($this->settings['only_authenticated']) && !$this->looksAuthenticated()) {
      return FALSE;
    }

    foreach ((array) ($this->settings['exclude_paths'] ?? []) as $excluded) {
      if ($excluded !== '' && str_starts_with($path, (string) $excluded)) {
        return FALSE;
      }
    }

    $prefixes = array_filter((array) ($this->settings['path_prefix'] ?? []));
    if ($prefixes !== [] && !$this->matchesAnyPrefix($path, $prefixes)) {
      return FALSE;
    }

    $rate = (int) ($this->settings['sample_rate'] ?? 0);
    if ($rate < 1) {
      return FALSE;
    }
    if ($rate === 1) {
      $this->reason = 'every request';
      return TRUE;
    }

    try {
      $sampled = random_int(1, $rate) === 1;
    }
    catch (\Throwable) {
      // Fail closed: if randomness is unavailable, do not instrument.
      return FALSE;
    }

    if ($sampled) {
      $this->reason = sprintf('1 in %d', $rate);
    }
    return $sampled;
  }

  /**
   * Checks the profiling token against the request.
   *
   * @param string $expected
   *   The token configured in settings.php.
   *
   * @return bool
   *   TRUE when the request carries the token.
   */
  private function hasValidToken(string $expected): bool {
    $provided = (string) ($this->server['HTTP_X_CACHE_LENS'] ?? '');
    if ($provided === '') {
      $provided = (string) ($this->cookies['cache_lens'] ?? '');
    }
    return $provided !== '' && hash_equals($expected, $provided);
  }

  /**
   * Detects a session cookie without booting the session subsystem.
   *
   * @return bool
   *   TRUE when the request carries something that looks like a session.
   */
  private function looksAuthenticated(): bool {
    foreach (array_keys($this->cookies) as $name) {
      $name = (string) $name;
      if (str_starts_with($name, 'SESS') || str_starts_with($name, 'SSESS')) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Checks the path against the configured prefixes.
   *
   * @param string $path
   *   The request path.
   * @param array $prefixes
   *   The configured prefixes.
   *
   * @return bool
   *   TRUE when at least one prefix matches.
   */
  private function matchesAnyPrefix(string $path, array $prefixes): bool {
    foreach ($prefixes as $prefix) {
      if (str_starts_with($path, (string) $prefix)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
