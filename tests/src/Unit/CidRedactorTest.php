<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\cache_lens\Report\CidRedactor;

/**
 * Tests the removal of request data from cache IDs.
 *
 * Cache context values are written verbatim into cache IDs, and several of the
 * contexts core ships carry the raw request: the session cookie, the
 * Authorization header, whatever the visitor typed into a query argument. A
 * report that printed them back would be a disclosure vector, and the
 * fragmentation figures it exists to show only ever need to tell values apart.
 *
 * @coversDefaultClass \Drupal\cache_lens\Report\CidRedactor
 * @group cache_lens
 */
final class CidRedactorTest extends UnitTestCase {

  /**
   * The shape a redacted value is replaced by.
   */
  private const REDACTED = '/^#[0-9a-f]{8}$/';

  /**
   * Sensitive context values are replaced by a short hash.
   *
   * @covers ::redact
   *
   * @dataProvider providerSensitiveContexts
   */
  public function testSensitiveValuesAreHashed(string $token): void {
    $redactor = new CidRedactor();
    $cid = sprintf('view:frontpage:[%s]=super-secret-value', $token);

    $redacted = $redactor->redact($cid);

    $this->assertStringStartsWith(sprintf('view:frontpage:[%s]=', $token), $redacted);
    $this->assertStringNotContainsString('super-secret-value', $redacted);
    $this->assertMatchesRegularExpression(
      self::REDACTED,
      substr($redacted, strlen(sprintf('view:frontpage:[%s]=', $token))),
    );
  }

  /**
   * Provides context tokens whose values must never be displayed.
   *
   * @return array<string, array{0: string}>
   *   Test cases, each a cache context token.
   */
  public static function providerSensitiveContexts(): array {
    return [
      'the cookie jar' => ['cookies'],
      'one named cookie' => ['cookies:SESSabc'],
      'request headers' => ['headers'],
      'one named header' => ['headers:Authorization'],
      'the session' => ['session'],
      'the client address' => ['ip'],
      'every query argument' => ['url.query_args'],
      'one named query argument' => ['url.query_args:search'],
      'the request path' => ['url.path'],
      'the site' => ['url.site'],
      'the whole url' => ['url'],
      'the permission set' => ['user.permissions'],
      'a private temporary store' => ['private_temp_store'],
    ];
  }

  /**
   * Contexts that carry no request data are left exactly as they were.
   *
   * @covers ::redact
   *
   * @dataProvider providerHarmlessContexts
   */
  public function testHarmlessValuesAreUntouched(string $token, string $value): void {
    $redactor = new CidRedactor();
    $cid = sprintf('view:frontpage:[%s]=%s', $token, $value);

    $this->assertSame($cid, $redactor->redact($cid));
  }

  /**
   * Provides context tokens whose values are safe to display.
   *
   * @return array<string, array{0: string, 1: string}>
   *   Test cases, each a cache context token and one of its values.
   */
  public static function providerHarmlessContexts(): array {
    return [
      'the active theme' => ['theme', 'olivero'],
      'the interface language' => ['languages:language_interface', 'en'],
      'the user role set' => ['user.roles', 'authenticated'],
      'the request format' => ['request_format', 'html'],
      'a token whose name merely starts the same way' => ['urlish', 'value'],
      'a token whose name merely ends the same way' => ['my.cookies', 'value'],
    ];
  }

  /**
   * One cache ID can carry both kinds of context at once.
   *
   * @covers ::redact
   */
  public function testOnlyTheSensitivePartOfTheCacheIdChanges(): void {
    $redactor = new CidRedactor();
    $cid = 'render:block:[user.permissions]=abcdef0123:[theme]=olivero:[languages:language_interface]=en';

    $redacted = $redactor->redact($cid);

    $this->assertStringNotContainsString('abcdef0123', $redacted);
    $this->assertStringContainsString('[theme]=olivero', $redacted);
    $this->assertStringContainsString('[languages:language_interface]=en', $redacted);
    $this->assertStringStartsWith('render:block:[user.permissions]=#', $redacted);
  }

  /**
   * A cache ID with no context values passes through unchanged.
   *
   * @covers ::redact
   *
   * @dataProvider providerCacheIdsWithoutContexts
   */
  public function testCacheIdsWithoutContextsPassThrough(string $cid): void {
    $this->assertSame($cid, (new CidRedactor())->redact($cid));
  }

  /**
   * Provides cache IDs that carry no cache context values.
   *
   * @return array<string, array{0: string}>
   *   Test cases, each a cache ID.
   */
  public static function providerCacheIdsWithoutContexts(): array {
    return [
      'a plain entity cache ID' => ['entity_view:node:1:full'],
      'a configuration cache ID' => ['config:system.site'],
      'a discovery cache ID' => ['entity_type'],
      'an empty cache ID' => [''],
      'a cache ID with brackets but no assignment' => ['values[0]'],
    ];
  }

  /**
   * A context that was declared but carried no value stays readable.
   *
   * An empty value discloses nothing, and replacing it with a hash would make
   * every empty context look like a distinct one in the fragmentation report.
   *
   * @covers ::redact
   */
  public function testEmptyValuesAreLeftAlone(): void {
    $cid = 'render:block:[cookies:big_pipe_nojs]=:[theme]=olivero';

    $this->assertSame($cid, (new CidRedactor())->redact($cid));
  }

  /**
   * The hash is stable, so the report can still tell values apart.
   *
   * @covers ::redact
   */
  public function testTheHashIsStableAndDistinguishing(): void {
    $redactor = new CidRedactor();

    $first = $redactor->redact('render:[ip]=203.0.113.9');
    $again = $redactor->redact('render:[ip]=203.0.113.9');
    $other = $redactor->redact('render:[ip]=198.51.100.4');

    $this->assertSame($first, $again);
    $this->assertNotSame($first, $other);
  }

  /**
   * Redaction can be turned off, which is a choice and not a default.
   *
   * @covers ::redact
   */
  public function testRedactionCanBeDisabled(): void {
    $cid = 'render:block:[user.permissions]=abcdef0123:[theme]=olivero';

    $this->assertSame($cid, (new CidRedactor(FALSE))->redact($cid));
    $this->assertNotSame($cid, (new CidRedactor(TRUE))->redact($cid));
  }

  /**
   * A site can name further contexts of its own as sensitive.
   *
   * @covers ::redact
   */
  public function testExtraTokensAreHonoured(): void {
    $redactor = new CidRedactor(TRUE, ['tenant']);
    $cid = 'render:block:[tenant]=acme-corp:[theme]=olivero';

    $redacted = $redactor->redact($cid);

    $this->assertStringNotContainsString('acme-corp', $redacted);
    $this->assertStringContainsString('[theme]=olivero', $redacted);
  }

  /**
   * An extra token covers its parameterised forms as well.
   *
   * @covers ::redact
   */
  public function testExtraTokensCoverTheirParameters(): void {
    $redactor = new CidRedactor(TRUE, ['tenant']);

    $redacted = $redactor->redact('render:block:[tenant:region]=acme-eu');

    $this->assertStringNotContainsString('acme-eu', $redacted);
  }

  /**
   * A query string value is request data wherever it appears in a cache ID.
   *
   * The internal page cache uses the request URL itself as the cache ID, so
   * there is no cache context to recognise and nothing in brackets to match:
   * the identifier simply is whatever the visitor typed. A password reset
   * token, an unsubscribe token or an email address arrives that way, and the
   * report would have printed it back verbatim on an admin page.
   *
   * @covers ::redact
   *
   * @dataProvider providerQueryStrings
   */
  public function testQueryStringValuesAreHashed(string $cid, string $secret): void {
    $redacted = (new CidRedactor())->redact($cid);

    $this->assertStringNotContainsString($secret, $redacted);
  }

  /**
   * Provides cache IDs whose query string carries something private.
   *
   * @return array<string, array{0: string, 1: string}>
   *   Test cases, each a cache ID and the value that must not survive it.
   */
  public static function providerQueryStrings(): array {
    return [
      'a bare path' => ['/?token=abc123', 'abc123'],
      'a full URL' => ['https://example.com/user/reset?token=abc123', 'abc123'],
      'an email address' => ['/subscribe?mail=someone@example.com', 'someone@example.com'],
      'the second of several parameters' => ['/search?page=2&q=my+private+search', 'my+private+search'],
      'a destination pointing somewhere else' => ['/user/login?destination=/admin/people/3', '/admin/people/3'],
    ];
  }

  /**
   * The parameter names survive, because they are the finding.
   *
   * Knowing that a page varies by "utm_source" is exactly what a fragmentation
   * report exists to say. The value is what leaks and the name is what informs,
   * so they are treated differently rather than the whole query being dropped.
   *
   * @covers ::redact
   */
  public function testQueryParameterNamesSurviveRedaction(): void {
    $redacted = (new CidRedactor())->redact('/news?utm_source=newsletter&page=2');

    $this->assertStringStartsWith('/news?utm_source=#', $redacted);
    $this->assertStringContainsString('&page=#', $redacted);
    $this->assertMatchesRegularExpression(
      '#^/news\?utm_source=\#[0-9a-f]{8}&page=\#[0-9a-f]{8}$#',
      $redacted,
    );
  }

  /**
   * Two visitors with the same query argument are still recognisably the same.
   *
   * @covers ::redact
   */
  public function testQueryHashesAreStableAndDistinguishing(): void {
    $redactor = new CidRedactor();

    $first = $redactor->redact('/?token=abc123');
    $again = $redactor->redact('/?token=abc123');
    $other = $redactor->redact('/?token=def456');

    $this->assertSame($first, $again);
    $this->assertNotSame($first, $other);
  }

  /**
   * A parameter with no value discloses nothing and is left readable.
   *
   * @covers ::redact
   */
  public function testEmptyQueryValuesAreLeftAlone(): void {
    $cid = '/search?q=&page=';

    $this->assertSame($cid, (new CidRedactor())->redact($cid));
  }

  /**
   * The cache ID the internal page cache really uses is redacted.
   *
   * Core builds it as the absolute URL followed by the request format, so it
   * carries the query string of the request that was cached and nothing that
   * looks like a cache context at all. The page it identifies remains legible,
   * which is what makes the row useful.
   *
   * @covers ::redact
   *
   * @see \Drupal\page_cache\StackMiddleware\PageCache::getCacheId()
   */
  public function testTheInternalPageCacheIdIsRedacted(): void {
    $redacted = (new CidRedactor())->redact('https://example.com/user/reset?token=s3cr3t:html');

    $this->assertStringNotContainsString('s3cr3t', $redacted);
    $this->assertStringStartsWith('https://example.com/user/reset?token=#', $redacted);
  }

  /**
   * Turning redaction off leaves the query string alone as well.
   *
   * @covers ::redact
   */
  public function testDisabledRedactionKeepsTheQueryString(): void {
    $cid = '/?token=abc123';

    $this->assertSame($cid, (new CidRedactor(FALSE))->redact($cid));
  }

  /**
   * A context value that contains a colon is hashed whole, not up to it.
   *
   * The url context is the full request URI and therefore always contains
   * "://". An earlier pattern stopped the value at the first colon, so it
   * hashed the word "https" and wrote the rest — host, path and any one-time
   * token in it — to the report in the clear, under a setting the README
   * describes as redacting that context.
   *
   * @covers ::redact
   *
   * @dataProvider providerValuesContainingColons
   */
  public function testValuesContainingColonsAreHashedWhole(string $token, string $value): void {
    $cid = sprintf('render:block:[%s]=%s:[theme]=olivero', $token, $value);

    $redacted = (new CidRedactor())->redact($cid);

    $this->assertStringNotContainsString($value, $redacted);
    // Whatever followed the colon must not survive either.
    $this->assertStringNotContainsString(explode(':', $value)[1] ?? '@', $redacted);
    // The harmless context after it is still readable.
    $this->assertStringContainsString('[theme]=olivero', $redacted);
    $this->assertStringStartsWith(sprintf('render:block:[%s]=#', $token), $redacted);
  }

  /**
   * Provides sensitive context values that contain a colon.
   *
   * @return array<string, array{0: string, 1: string}>
   *   Test cases, each a context token and a value carrying a colon.
   */
  public static function providerValuesContainingColons(): array {
    return [
      'a one-time login URL' => ['url', 'https://example.com/user/reset/1/1700000000/SECRETTOKEN'],
      'the site context' => ['url.site', 'https://example.com'],
      'a referer header' => ['headers:referer', 'https://example.com/private/page'],
      'a cookie value with colons' => ['cookies:SESSabc', 'aa:bb:cc'],
      'a session identifier' => ['session', 'sid:9f8e7d6c'],
    ];
  }

  /**
   * A one-time login link is a credential, and it arrives in the path.
   *
   * The path is not a cache ID, so it used to reach the report untouched: a
   * sample of a password reset produced a row whose page column was a working
   * login link for whoever could read the report.
   *
   * @covers ::redactPath
   */
  public function testOneTimeLoginPathsAreRedacted(): void {
    $path = '/user/reset/1/1786262817/804YTFM8AKCbQeI9cIHi1JYGzKHWiwdABVUv5PC_MY8/login';

    $redacted = (new CidRedactor())->redactPath($path, 'user.reset.login');

    $this->assertStringNotContainsString('804YTFM8AKCbQeI9cIHi1JYGzKHWiwdABVUv5PC_MY8', $redacted);
    // The page stays recognisable: only the credential is replaced. The
    // trailing word is part of the route rather than of the secret, and it is
    // what tells the login step apart from the form that precedes it.
    $this->assertStringStartsWith('/user/reset/1/', $redacted);
    $this->assertStringEndsWith('/login', $redacted);
  }

  /**
   * An opaque token is redacted whatever route it arrived on.
   *
   * The route list covers what core builds one-time links with. Anything else
   * long enough and mixed enough to be a generated token is redacted on its
   * shape alone, because a contributed module's token is a credential too.
   *
   * @covers ::redactPath
   */
  public function testAnOpaqueSegmentIsRedactedOnItsShape(): void {
    $redacted = (new CidRedactor())->redactPath('/download/xY7bQ2mZ9kLp4RtW8vNc3/file', '');

    $this->assertStringNotContainsString('xY7bQ2mZ9kLp4RtW8vNc3', $redacted);
    $this->assertStringStartsWith('/download/#', $redacted);
    $this->assertStringEndsWith('/file', $redacted);
  }

  /**
   * An ordinary path survives intact, which is the whole point of keeping it.
   *
   * A reader recognises a page by its path. Redacting a long URL alias would
   * make the report unusable to protect nothing, so only mixed case together
   * with digits counts as a token.
   *
   * @covers ::redactPath
   *
   * @dataProvider providerOrdinaryPaths
   */
  public function testAnOrdinaryPathIsLeftAlone(string $path): void {
    $this->assertSame($path, (new CidRedactor())->redactPath($path, 'entity.node.canonical'));
  }

  /**
   * Provides paths that must never be redacted.
   *
   * @return array<string, array{0: string}>
   *   Test cases, each a request path.
   */
  public static function providerOrdinaryPaths(): array {
    return [
      'front page' => ['/'],
      'node' => ['/node/42'],
      'a long hyphenated alias' => ['/blog/2026/how-we-cut-our-cache-round-trips-in-half'],
      'an admin path' => ['/admin/reports/status'],
      'a language prefix' => ['/es/nodo/42'],
    ];
  }

  /**
   * Turning redaction off leaves the path alone too.
   *
   * @covers ::redactPath
   */
  public function testDisabledRedactionKeepsThePath(): void {
    $path = '/user/reset/1/1786262817/804YTFM8AKCbQeI9cIHi1JYGzKHWiwdABVUv5PC_MY8/login';

    $this->assertSame($path, (new CidRedactor(FALSE))->redactPath($path, 'user.reset.login'));
  }

}
