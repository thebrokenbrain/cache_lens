<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Functional;

use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the pages answer, and answer only to those allowed to see them.
 *
 * Every page in this module renders diagnostic detail about traffic served to
 * real users, so who can open it is a security property rather than a
 * convenience. Until this class existed nothing loaded any of them: the
 * controller could throw on an empty site, a route could be left open, and the
 * whole suite still passed.
 *
 * @group cache_lens
 */
#[RunTestsInSeparateProcesses]
final class ReportPagesTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['cache_lens'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Every page renders on a site that has never recorded a sample.
   *
   * The empty state is the first thing a new user sees, and the one most
   * likely to divide by zero.
   *
   * @dataProvider providerReportPages
   */
  public function testPagesRenderForPermittedUsers(string $path): void {
    $this->drupalLogin($this->drupalCreateUser([
      'view cache lens reports',
      'administer cache lens',
    ]));

    $this->drupalGet($path);

    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextNotContains('Error');

    // A placeholder that was declared and never passed reaches the screen
    // verbatim, which has happened. Matched against the visible text rather
    // than the markup, and only where a space precedes it, so that neither
    // CSS nor an email address counts.
    $this->assertDoesNotMatchRegularExpression(
      '/\s[@%][a-z][a-z_]+\b/',
      $this->getSession()->getPage()->getText(),
      'The page shows a placeholder that was never replaced.',
    );
  }

  /**
   * Provides every page the module publishes.
   *
   * @return array<string, array{0: string}>
   *   Test cases, each a path.
   */
  public static function providerReportPages(): array {
    return [
      'the sample list' => ['/admin/reports/cache-lens'],
      'the by-page view' => ['/admin/reports/cache-lens/page'],
      'the configuration audit' => ['/admin/reports/cache-lens/audit'],
      'the module status page' => ['/admin/config/development/cache-lens'],
      'the discard confirmation' => ['/admin/reports/cache-lens/clear'],
    ];
  }

  /**
   * A user with neither permission reaches none of it.
   *
   * @dataProvider providerEveryRoute
   */
  public function testPagesAreClosedToUsersWithoutPermission(string $path): void {
    $this->drupalLogin($this->drupalCreateUser([]));

    $this->drupalGet($path);

    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * An anonymous visitor reaches none of it either.
   *
   * @dataProvider providerEveryRoute
   */
  public function testPagesAreClosedToAnonymousVisitors(string $path): void {
    $this->drupalGet($path);

    // Anonymous users are sent to log in rather than told the page exists.
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Provides every route, including the exports.
   *
   * @return array<string, array{0: string}>
   *   Test cases, each a path.
   */
  public static function providerEveryRoute(): array {
    return [
      'the sample list' => ['/admin/reports/cache-lens'],
      'the by-page view' => ['/admin/reports/cache-lens/page'],
      'the configuration audit' => ['/admin/reports/cache-lens/audit'],
      'the module status page' => ['/admin/config/development/cache-lens'],
      'the discard confirmation' => ['/admin/reports/cache-lens/clear'],
      'the whole-set export' => ['/admin/reports/cache-lens/export'],
    ];
  }

  /**
   * Reading the reports does not confer the right to discard samples.
   *
   * The two permissions are separate on purpose: one exposes diagnostic detail,
   * the other changes state.
   */
  public function testReadingDoesNotAllowDiscarding(): void {
    $this->drupalLogin($this->drupalCreateUser(['view cache lens reports']));

    $this->drupalGet('/admin/reports/cache-lens');
    $this->assertSession()->statusCodeEquals(200);

    $this->drupalGet('/admin/reports/cache-lens/clear');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Someone who may only administer still gets a page they can act on.
   *
   * Discarding needs "administer cache lens" while the report needs the other
   * permission, and neither implies the other. Both confirming and cancelling
   * used to land such a user on a 403, leaving them unable to tell whether the
   * samples had gone.
   */
  public function testAdministeringWithoutReadingStillWorks(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer cache lens']));

    $this->drupalGet('/admin/config/development/cache-lens');
    $this->assertSession()->statusCodeEquals(200);
    // No links offered to a page this user cannot open.
    $this->assertSession()->linkNotExists('Recent samples');

    $this->drupalGet('/admin/reports/cache-lens/clear');
    $this->assertSession()->statusCodeEquals(200);
    $this->submitForm([], 'Confirm');

    // Landed somewhere readable, not on an access denied page.
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Stored samples discarded.');
  }

  /**
   * The export answers as JSON and carries its own field guide.
   */
  public function testTheExportIsServedAsJson(): void {
    $this->drupalLogin($this->drupalCreateUser(['view cache lens reports']));

    $this->drupalGet('/admin/reports/cache-lens/export');

    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseHeaderContains('Content-Type', 'application/json');

    $document = json_decode($this->getSession()->getPage()->getContent(), TRUE);
    $this->assertIsArray($document);
    // The guide is what makes the file readable somewhere else, so its absence
    // is a defect rather than a detail.
    $this->assertArrayHasKey('how_to_read_this', $document);
    $this->assertArrayHasKey('configuration_audit', $document);
    $this->assertSame(1, $document['cache_lens']['format_version']);
  }

  /**
   * The module contributes its own rows to the site status report.
   *
   * Drupal 11.3 changed how these are collected and made the old attribute
   * stop the procedural hook running, so the module disappeared from this page
   * entirely on the newer branch. Nothing noticed, because nothing looked.
   */
  public function testTheStatusReportCarriesTheModuleRows(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer site configuration']));

    $this->drupalGet('/admin/reports/status');

    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Cache Lens sampling');
    $this->assertSession()->pageTextContains('Cache Lens sample storage');
  }

  /**
   * A column definition survives being put into a title attribute.
   *
   * Twig hands MarkupInterface through its autoescaping untouched, and a
   * translated string is one. Four of the definitions in this report contain a
   * double quote, so interpolating them into title="..." closed the attribute
   * at the first quote and threw away the rest of the sentence. Those tooltips
   * are how every column explains itself to a reader who is not an expert.
   *
   * Only reproducible in English: the Spanish translation uses angle quotes,
   * which is why reviewing the interface in Spanish never showed it.
   */
  public function testColumnDefinitionsSurviveTheTitleAttribute(): void {
    $this->drupalLogin($this->drupalCreateUser(['view cache lens reports']));

    // The by-page view carries a column definition even with nothing stored,
    // so the mechanism can be checked on an empty site. Every definition in
    // the report is built by the same method, so escaping one escapes all.
    $this->drupalGet('/admin/reports/cache-lens/page');
    $this->assertSession()->statusCodeEquals(200);

    // The definitions really are rendered, so the assertion below is not
    // passing merely because there is nothing to check.
    $this->assertSession()->responseMatches('/<abbr title="[^"]/');

    // A quote that reached the markup unescaped would have ended the attribute
    // early, leaving title="" followed by rubbish.
    $this->assertSession()->responseNotMatches('/title=""[A-Za-z]/');
  }

  /**
   * A sample identifier that never existed is a 404, not an error.
   */
  public function testUnknownSamplesAreNotFound(): void {
    $this->drupalLogin($this->drupalCreateUser(['view cache lens reports']));

    $this->drupalGet('/admin/reports/cache-lens/sample/0123456789abcdef');

    $this->assertSession()->statusCodeEquals(404);
  }

}
