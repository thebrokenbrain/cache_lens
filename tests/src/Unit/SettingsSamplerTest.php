<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\cache_lens\Sampler\SettingsSampler;

/**
 * Tests the settings driven sampling decision.
 *
 * The sampler is the one component that runs on every single request of a site
 * that has the module installed, including the ones it decides not to measure,
 * so its default answer has to be "no" for every reason it could possibly have.
 * The constructor takes the environment as three plain arrays precisely so that
 * those reasons can be exercised here without touching a superglobal.
 *
 * @coversDefaultClass \Drupal\cache_lens\Sampler\SettingsSampler
 * @group cache_lens
 */
final class SettingsSamplerTest extends UnitTestCase {

  /**
   * Settings that would sample every request, as a base for the variations.
   */
  private const ALWAYS = [
    'enabled' => TRUE,
    'sample_rate' => 1,
    'cli' => TRUE,
  ];

  /**
   * A site that never configured the module is never measured.
   *
   * @covers ::isActive
   */
  public function testUnconfiguredIsInactive(): void {
    $sampler = new SettingsSampler([], [], []);

    $this->assertFalse($sampler->isActive());
    $this->assertSame('not sampled', $sampler->getReason());
  }

  /**
   * The kill switch is the absence of the enabled flag, not its value.
   *
   * @covers ::isActive
   */
  public function testDisabledIsInactive(): void {
    $sampler = new SettingsSampler(
      ['enabled' => FALSE, 'sample_rate' => 1, 'cli' => TRUE],
      [],
      [],
    );

    $this->assertFalse($sampler->isActive());
  }

  /**
   * A sample rate of one means every request.
   *
   * @covers ::isActive
   */
  public function testEnabledWithFullSampleRateIsActive(): void {
    $sampler = new SettingsSampler(self::ALWAYS, [], []);

    $this->assertTrue($sampler->isActive());
    $this->assertSame('every request', $sampler->getReason());
  }

  /**
   * A sample rate below one disables sampling entirely.
   *
   * @covers ::isActive
   */
  public function testZeroSampleRateIsInactive(): void {
    $sampler = new SettingsSampler(
      ['enabled' => TRUE, 'sample_rate' => 0, 'cli' => TRUE],
      [],
      [],
    );

    $this->assertFalse($sampler->isActive());
  }

  /**
   * The decision is taken once and reused for the rest of the request.
   *
   * A rate of two makes every fresh decision a coin toss, so fifty identical
   * answers cannot plausibly be anything but a memoised one.
   *
   * @covers ::isActive
   */
  public function testTheDecisionIsMemoised(): void {
    $sampler = new SettingsSampler(
      ['enabled' => TRUE, 'sample_rate' => 2, 'cli' => TRUE],
      [],
      [],
    );

    $first = $sampler->isActive();
    for ($i = 0; $i < 50; $i++) {
      $this->assertSame($first, $sampler->isActive());
    }
  }

  /**
   * A session cookie is what stands in for an authenticated visitor.
   *
   * @covers ::isActive
   *
   * @dataProvider providerAuthenticationCookies
   */
  public function testOnlyAuthenticated(array $cookies, bool $expected): void {
    $sampler = new SettingsSampler(
      self::ALWAYS + ['only_authenticated' => TRUE],
      [],
      $cookies,
    );

    $this->assertSame($expected, $sampler->isActive());
  }

  /**
   * Provides cookie sets against the expected sampling decision.
   *
   * @return array<string, array{0: array<string, string>, 1: bool}>
   *   Test cases, each a cookie jar and the decision it should produce.
   */
  public static function providerAuthenticationCookies(): array {
    return [
      'no cookies at all' => [[], FALSE],
      'an unrelated cookie' => [['has_js' => '1'], FALSE],
      'an insecure session' => [['SESSabc123' => 'value'], TRUE],
      'a secure session' => [['SSESSabc123' => 'value'], TRUE],
      'a session among others' => [['has_js' => '1', 'SESSabc123' => 'v'], TRUE],
    ];
  }

  /**
   * Without the flag the visitor's session is nobody's business.
   *
   * @covers ::isActive
   */
  public function testAnonymousIsSampledWhenAuthenticationIsNotRequired(): void {
    $sampler = new SettingsSampler(self::ALWAYS, [], []);

    $this->assertTrue($sampler->isActive());
  }

  /**
   * A prefix list restricts sampling to the paths under investigation.
   *
   * @covers ::isActive
   *
   * @dataProvider providerPathPrefixes
   */
  public function testPathPrefixFiltering(string $uri, bool $expected): void {
    $sampler = new SettingsSampler(
      self::ALWAYS + ['path_prefix' => ['/admin', '/node']],
      ['REQUEST_URI' => $uri],
      [],
    );

    $this->assertSame($expected, $sampler->isActive());
  }

  /**
   * Provides request URIs against the expected sampling decision.
   *
   * @return array<string, array{0: string, 1: bool}>
   *   Test cases, each a request URI and the decision it should produce.
   */
  public static function providerPathPrefixes(): array {
    return [
      'first prefix' => ['/admin/content', TRUE],
      'second prefix' => ['/node/1', TRUE],
      'prefix with a query string' => ['/admin/content?page=2', TRUE],
      'the prefix itself' => ['/admin', TRUE],
      'outside every prefix' => ['/user/login', FALSE],
      'the front page' => ['/', FALSE],
    ];
  }

  /**
   * An empty prefix list means no restriction rather than no requests.
   *
   * @covers ::isActive
   */
  public function testAnEmptyPathPrefixListDoesNotFilter(): void {
    $sampler = new SettingsSampler(
      self::ALWAYS + ['path_prefix' => ['', NULL]],
      ['REQUEST_URI' => '/user/login'],
      [],
    );

    $this->assertTrue($sampler->isActive());
  }

  /**
   * Excluded paths are dropped even when they match a prefix.
   *
   * @covers ::isActive
   *
   * @dataProvider providerExcludedPaths
   */
  public function testExcludePaths(string $uri, bool $expected): void {
    $sampler = new SettingsSampler(
      self::ALWAYS + ['exclude_paths' => ['/user', '/system/files']],
      ['REQUEST_URI' => $uri],
      [],
    );

    $this->assertSame($expected, $sampler->isActive());
  }

  /**
   * Provides request URIs against the expected sampling decision.
   *
   * @return array<string, array{0: string, 1: bool}>
   *   Test cases, each a request URI and the decision it should produce.
   */
  public static function providerExcludedPaths(): array {
    return [
      'an excluded path' => ['/user/login', FALSE],
      'another excluded path' => ['/system/files/x.css', FALSE],
      'a path sharing the prefix' => ['/users-list', FALSE],
      'an unrelated path' => ['/node/1', TRUE],
    ];
  }

  /**
   * The module never measures its own pages.
   *
   * Sampling the report would report the report, which is both useless and a
   * reliable way to make the page that displays the numbers the slowest one.
   *
   * @covers ::isActive
   *
   * @dataProvider providerSelfPaths
   */
  public function testTheModulesOwnPathsAreNeverSampled(string $uri): void {
    // The token is supplied as well, because it is the strongest reason the
    // sampler has to say yes and it must still lose to this rule.
    $sampler = new SettingsSampler(
      self::ALWAYS + ['token' => 'secret-token'],
      ['REQUEST_URI' => $uri, 'HTTP_X_CACHE_LENS' => 'secret-token'],
      [],
    );

    $this->assertFalse($sampler->isActive());
  }

  /**
   * Provides the module's own paths.
   *
   * @return array<string, array{0: string}>
   *   Test cases, each a request URI belonging to the module itself.
   */
  public static function providerSelfPaths(): array {
    return [
      'the report' => ['/admin/reports/cache-lens'],
      'a stored sample' => ['/admin/reports/cache-lens/sample/abc123'],
      'the audit' => ['/admin/reports/cache-lens/audit'],
      'the settings page' => ['/admin/config/development/cache-lens'],
    ];
  }

  /**
   * Command line requests are skipped unless they are explicitly opted in.
   *
   * Cron and Drush do not resemble the traffic anybody is trying to explain,
   * and measuring them by accident fills the report with samples nobody asked
   * for.
   *
   * @covers ::isActive
   */
  public function testCommandLineRequestsAreSkippedByDefault(): void {
    if (PHP_SAPI !== 'cli') {
      $this->markTestSkipped('This assertion only means anything under the CLI SAPI.');
    }

    $withoutOptIn = new SettingsSampler(
      ['enabled' => TRUE, 'sample_rate' => 1],
      [],
      [],
    );
    $withOptIn = new SettingsSampler(
      ['enabled' => TRUE, 'sample_rate' => 1, 'cli' => TRUE],
      [],
      [],
    );

    $this->assertFalse($withoutOptIn->isActive());
    $this->assertTrue($withOptIn->isActive());
  }

  /**
   * A valid token samples a request the sample rate would have skipped.
   *
   * @covers ::isActive
   */
  public function testValidHeaderTokenWinsOverTheSampleRate(): void {
    $sampler = new SettingsSampler(
      ['enabled' => TRUE, 'sample_rate' => 0, 'token' => 'secret-token'],
      ['HTTP_X_CACHE_LENS' => 'secret-token'],
      [],
    );

    $this->assertTrue($sampler->isActive());
    $this->assertSame('token', $sampler->getReason());
  }

  /**
   * The token is also accepted from a cookie, for browser sessions.
   *
   * @covers ::isActive
   */
  public function testValidCookieTokenIsAccepted(): void {
    $sampler = new SettingsSampler(
      ['enabled' => TRUE, 'sample_rate' => 0, 'token' => 'secret-token'],
      [],
      ['cache_lens' => 'secret-token'],
    );

    $this->assertTrue($sampler->isActive());
    $this->assertSame('token', $sampler->getReason());
  }

  /**
   * The token overrides the filters, so one request can always be profiled.
   *
   * @covers ::isActive
   */
  public function testValidTokenWinsOverThePathFilters(): void {
    $sampler = new SettingsSampler(
      [
        'enabled' => TRUE,
        'sample_rate' => 0,
        'token' => 'secret-token',
        'only_authenticated' => TRUE,
        'path_prefix' => ['/admin'],
        'exclude_paths' => ['/node'],
      ],
      ['REQUEST_URI' => '/node/1', 'HTTP_X_CACHE_LENS' => 'secret-token'],
      [],
    );

    $this->assertTrue($sampler->isActive());
  }

  /**
   * A wrong token is worth exactly as much as no token.
   *
   * @covers ::isActive
   *
   * @dataProvider providerInvalidTokens
   */
  public function testAnInvalidTokenDoesNotSample(array $server, array $cookies): void {
    $sampler = new SettingsSampler(
      ['enabled' => TRUE, 'sample_rate' => 0, 'token' => 'secret-token'],
      $server,
      $cookies,
    );

    $this->assertFalse($sampler->isActive());
    $this->assertSame('not sampled', $sampler->getReason());
  }

  /**
   * Provides tokens that must not sample the request.
   *
   * @return array<string, array{0: array<string, string>, 1: array<string, string>}>
   *   Test cases, each a server environment and a cookie jar.
   */
  public static function providerInvalidTokens(): array {
    return [
      'no token supplied' => [[], []],
      'a wrong header token' => [['HTTP_X_CACHE_LENS' => 'wrong'], []],
      'an empty header token' => [['HTTP_X_CACHE_LENS' => ''], []],
      'a wrong cookie token' => [[], ['cache_lens' => 'wrong']],
      'a prefix of the token' => [['HTTP_X_CACHE_LENS' => 'secret'], []],
      'the token with padding' => [['HTTP_X_CACHE_LENS' => 'secret-token '], []],
    ];
  }

  /**
   * An empty configured token can never be matched by an empty header.
   *
   * @covers ::isActive
   */
  public function testAnEmptyConfiguredTokenIsIgnored(): void {
    $sampler = new SettingsSampler(
      ['enabled' => TRUE, 'sample_rate' => 0, 'token' => ''],
      ['HTTP_X_CACHE_LENS' => ''],
      [],
    );

    $this->assertFalse($sampler->isActive());
  }

}
