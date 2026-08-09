<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\cache_lens\Report\Diagnosis;
use Drupal\cache_lens\Report\DiagnosisEngine;

/**
 * Tests the sentence the module puts at the top of every sample.
 *
 * The verdict is the one part of the report a non-expert is guaranteed to
 * read, and the only part that tells them what to do. Until this class existed
 * nothing exercised it: a rule could fire on the wrong condition, name the
 * wrong bin or print a placeholder verbatim, and every test still passed. Two
 * of those three had happened.
 *
 * @coversDefaultClass \Drupal\cache_lens\Report\DiagnosisEngine
 * @group cache_lens
 */
final class DiagnosisEngineTest extends UnitTestCase {

  /**
   * The engine under test.
   */
  private DiagnosisEngine $engine;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->engine = new DiagnosisEngine();
    $this->engine->setStringTranslation($this->getStringTranslationStub());
  }

  /**
   * No sentence the module shows may contain an unreplaced placeholder.
   *
   * This is the cheapest possible test and it would have caught a real defect:
   * the tag rule announced "went to the database @n times" on screen, because
   * the placeholder was declared and never passed. It runs every rule.
   *
   * @covers ::diagnose
   *
   * @dataProvider providerEveryRule
   */
  public function testVerdictsLeaveNoPlaceholderUnreplaced(array $sample, ?array $baseline): void {
    $verdict = $this->engine->diagnose($sample, $baseline);

    $parts = [
      'headline' => $verdict->headline,
      'detail' => $verdict->detail,
      'action' => $verdict->action,
    ];

    foreach ($parts as $part => $text) {
      $this->assertDoesNotMatchRegularExpression(
        '/[@%:][a-z_]+/',
        $text,
        sprintf('The %s of the "%s" verdict still contains a placeholder: %s', $part, $verdict->id, $text),
      );
    }
  }

  /**
   * Every rule produces a level the interface knows how to render.
   *
   * @covers ::diagnose
   *
   * @dataProvider providerEveryRule
   */
  public function testVerdictsCarryLevelsTheInterfaceKnows(array $sample, ?array $baseline): void {
    $verdict = $this->engine->diagnose($sample, $baseline);

    $this->assertContains($verdict->level, [
      Diagnosis::ATTENTION,
      Diagnosis::WATCH,
      Diagnosis::CONTEXT,
      Diagnosis::UNRELIABLE,
      Diagnosis::HEALTHY,
    ]);
    $this->assertNotSame('', $verdict->headline, 'Every verdict says something.');
    $this->assertNotSame('', $verdict->id, 'Every verdict names the rule that fired.');
  }

  /**
   * Provides one sample per rule, each built to fire exactly that rule.
   *
   * @return array<string, array{0: array, 1: array|null}>
   *   Test cases, each a sample and a route baseline.
   */
  public static function providerEveryRule(): array {
    return [
      'healthy' => [self::sample(), NULL],
      'truncated' => [self::sample(['truncated' => TRUE]), NULL],
      'too few operations' => [self::sample([], ['ops' => 2]), NULL],
      'estimated' => [
        self::sample([
          'bins' => [
            [
              'bin' => 'render',
              'ms' => 1.0,
              'estimated' => TRUE,
              'backend_class' => 'Acme\\Backend',
            ],
          ],
        ], ['estimated' => TRUE]),
        NULL,
      ],
      'slow' => [self::sample(['cache_ms' => 150.0, 'wall_ms' => 300.0]), NULL],
      'cold' => [self::sample([], ['writes' => 40, 'hit_rate' => 10]), NULL],
      'outlier' => [
        self::sample([], ['round_trips' => 120]),
        ['samples' => 5, 'round_trips' => 20, 'cache_ms' => 5.0],
      ],
      'heavy, remote' => [
        self::sample([], ['round_trips' => 700, 'remote' => 700, 'network_ms' => 30.0]),
        NULL,
      ],
      'heavy, database only' => [
        self::sample([], ['round_trips' => 700, 'db' => 700, 'remote' => 0, 'network_ms' => 30.0]),
        NULL,
      ],
      'heavy, mixed' => [
        self::sample([], ['round_trips' => 700, 'remote' => 450, 'db' => 250, 'network_ms' => 30.0]),
        NULL,
      ],
      'heavy, all local' => [self::sample([], ['round_trips' => 700, 'remote' => 0, 'db' => 0]), NULL],
      'wasted fast tier' => [
        self::sample(
          ['bins' => [['bin' => 'config', 'ms' => 1.0, 'l1_stale' => 80]]],
          ['l1_hits' => 100, 'l1_stale' => 80],
        ),
        NULL,
      ],
      'tags on the database' => [
        self::sample([
          'checksums' => ['queries' => 40, 'provider' => 'Drupal\\Core\\Cache\\DatabaseCacheTagsChecksum'],
        ], ['remote' => 30]),
        NULL,
      ],
      'amplified' => [self::sample([], ['amplification' => 4.5, 'backed_lookups' => 40]), NULL],
    ];
  }

  /**
   * A page whose cache is entirely in the database is never called cheap.
   *
   * On a stock Drupal every bin is a database bin, so the remote count is zero
   * and the rule used to conclude that hundreds of SQL queries "never left
   * this machine, so they are cheap". They are neither free nor local, and on
   * the deployment this module was written for the database is a network hop
   * away just like the cache.
   *
   * @covers ::diagnose
   */
  public function testDatabaseTripsAreNotDescribedAsFree(): void {
    $verdict = $this->engine->diagnose(
      self::sample([], ['round_trips' => 700, 'remote' => 0, 'db' => 700, 'network_ms' => 30.0]),
    );

    $this->assertSame('heavy', $verdict->id);
    $this->assertStringNotContainsStringIgnoringCase('cheap', $verdict->detail);
    $this->assertStringNotContainsStringIgnoringCase('none of them left', $verdict->detail);
    // It says what they were, because that is what tells the reader what to do.
    $this->assertStringContainsStringIgnoringCase('database', $verdict->detail);
  }

  /**
   * A page that is merely busy does not displace a page with a real problem.
   *
   * "Heavy" says a page made a lot of trips and offers nothing to do about it.
   * While it was evaluated before the rules that name something to fix, it
   * swallowed them: on four measured pages that came back "heavy", the wasted
   * fast tier rule also matched, so the module said "this page went to the
   * cache 453 times" instead of "your in-process cache is warm and being
   * thrown away, find what writes to it".
   *
   * @covers ::diagnose
   *
   * @dataProvider providerCompetingRules
   */
  public function testActionableVerdictsWinOverMerelyBusyOnes(array $totals, string $expected): void {
    $sample = self::sample(
      ['bins' => [['bin' => 'config', 'ms' => 1.0, 'l1_stale' => 150]]],
      $totals,
    );

    $this->assertSame($expected, $this->engine->diagnose($sample)->id);
  }

  /**
   * Provides samples where more than one rule matches at once.
   *
   * @return array<string, array{0: array, 1: string}>
   *   Test cases, each a set of totals and the rule that should win.
   */
  public static function providerCompetingRules(): array {
    $busy = ['round_trips' => 900, 'remote' => 900, 'network_ms' => 40.0];

    return [
      'a wasted fast tier beats being busy' => [
        $busy + ['l1_hits' => 200, 'l1_stale' => 150],
        'wasted_fast_tier',
      ],
      'following signposts beats being busy' => [
        $busy + ['amplification' => 4.0, 'backed_lookups' => 40],
        'amplified',
      ],
      'busy on its own still gets said' => [$busy, 'heavy'],
    ];
  }

  /**
   * Tag validation on the database outranks anything merely worth a look.
   *
   * Its level is "needs attention" and its fix is one line in settings.php,
   * and it was being evaluated below two rules that only describe.
   *
   * @covers ::diagnose
   */
  public function testTagsOnTheDatabaseOutrankDescriptiveRules(): void {
    $sample = self::sample([
      'checksums' => [
        'queries' => 40,
        'provider' => 'Drupal\\Core\\Cache\\DatabaseCacheTagsChecksum',
      ],
    ], [
      // Busy enough for "heavy", and cold enough for "cold", at the same time.
      'round_trips' => 900,
      'remote' => 900,
      'writes' => 40,
      'hit_rate' => 10,
    ]);

    $verdict = $this->engine->diagnose($sample);

    $this->assertSame('tags_on_database', $verdict->id);
    $this->assertSame(Diagnosis::ATTENTION, $verdict->level);
  }

  /**
   * The slow verdict names the bin that cost the most time.
   *
   * Its headline is in milliseconds, so naming the bin with the most round
   * trips sent the reader to a row that was not the expensive one.
   *
   * @covers ::diagnose
   */
  public function testSlowVerdictNamesTheSlowestBin(): void {
    $sample = self::sample([
      'cache_ms' => 150.0,
      'wall_ms' => 300.0,
      'bins' => [
        // Stored order is by round trips, so the busy-but-cheap bin is first.
        ['bin' => 'config', 'ms' => 2.3, 'round_trips' => 200],
        ['bin' => 'discovery', 'ms' => 90.0, 'round_trips' => 3],
      ],
    ]);

    $verdict = $this->engine->diagnose($sample);

    $this->assertSame('slow', $verdict->id);
    $this->assertStringContainsString('discovery', $verdict->action);
    $this->assertStringNotContainsString('config', $verdict->action);
  }

  /**
   * The wasted fast tier rule fires at the share it says it fires at.
   *
   * The count of entries found in the fast tier already includes the ones that
   * were then discarded, so adding them again made the rule demand 67% waste
   * where the constant says 40%, and stay silent on a bin throwing away half
   * of its fast tier.
   *
   * @covers ::diagnose
   *
   * @dataProvider providerFastTierShares
   */
  public function testFastTierRuleFiresAtItsDeclaredShare(int $hits, int $stale, bool $expected): void {
    $verdict = $this->engine->diagnose(
      self::sample(['bins' => [['bin' => 'config', 'ms' => 1.0, 'l1_stale' => $stale]]], [
        'l1_hits' => $hits,
        'l1_stale' => $stale,
      ]),
    );

    $this->assertSame($expected, $verdict->id === 'wasted_fast_tier');
  }

  /**
   * Provides fast tier figures around the declared 40% threshold.
   *
   * @return array<string, array{0: int, 1: int, 2: bool}>
   *   Test cases: entries found in L1, of those discarded, and whether the
   *   rule should fire.
   */
  public static function providerFastTierShares(): array {
    return [
      // The share is what the constant declares; the absolute floor of fifty
      // discarded entries applies on top of it, so these are sized to clear it.
      'half of a warm tier thrown away' => [200, 100, TRUE],
      'just over the declared share' => [200, 90, TRUE],
      'just under the declared share' => [200, 70, FALSE],
      'a handful, which is normal on any site that writes' => [200, 20, FALSE],
      // Both conditions are needed: a small bin discarding everything is still
      // only a few entries, and firing on it turns the verdict into wallpaper.
      'a small bin discarding everything' => [15, 15, FALSE],
    ];
  }

  /**
   * A sample nobody can interpret is called unreliable before anything else.
   *
   * @covers ::diagnose
   */
  public function testIncompleteSamplesAreFlaggedBeforeAnythingElse(): void {
    // Slow enough to fire "slow", but truncated, so trust comes first.
    $sample = self::sample(['truncated' => TRUE, 'cache_ms' => 500.0, 'wall_ms' => 600.0]);

    $verdict = $this->engine->diagnose($sample);

    $this->assertSame(Diagnosis::UNRELIABLE, $verdict->level);
    $this->assertSame('unreliable', $verdict->id);
  }

  /**
   * The outlier rule stays quiet until the page has a history worth using.
   *
   * @covers ::diagnose
   *
   * @dataProvider providerBaselines
   */
  public function testOutlierRuleNeedsRealHistory(?array $baseline, bool $expected): void {
    $verdict = $this->engine->diagnose(self::sample([], ['round_trips' => 120]), $baseline);

    $this->assertSame($expected, $verdict->id === 'outlier');
  }

  /**
   * Provides baselines around the minimum sample count.
   *
   * @return array<string, array{0: array|null, 1: bool}>
   *   Test cases, each a baseline and whether the rule should fire.
   */
  public static function providerBaselines(): array {
    return [
      'no history at all' => [NULL, FALSE],
      'two samples is not history' => [['samples' => 2, 'round_trips' => 20, 'cache_ms' => 5.0], FALSE],
      'three samples and far above the median' => [['samples' => 3, 'round_trips' => 20, 'cache_ms' => 5.0], TRUE],
      'three samples and in line with them' => [['samples' => 3, 'round_trips' => 100, 'cache_ms' => 5.0], FALSE],
    ];
  }

  /**
   * Builds a sample that fires nothing, ready to be pushed over one threshold.
   *
   * @param array $overrides
   *   Top level fields to replace.
   * @param array $totals
   *   Total fields to replace.
   *
   * @return array
   *   An analysed sample.
   */
  private static function sample(array $overrides = [], array $totals = []): array {
    return array_merge([
      'cache_ms' => 5.0,
      'wall_ms' => 200.0,
      'truncated' => FALSE,
      'failures' => 0,
      'bins' => [['bin' => 'render', 'ms' => 5.0, 'round_trips' => 10]],
      'checksums' => ['queries' => 0, 'provider' => 'Drupal\\redis\\Cache\\RedisCacheTagsChecksum'],
      'totals' => array_merge([
        'ops' => 50,
        'round_trips' => 10,
        'remote' => 10,
        'db' => 0,
        'writes' => 2,
        'hit_rate' => 90,
        'network_ms' => 4.0,
        'l1_hits' => 0,
        'l1_stale' => 0,
        'estimated' => FALSE,
        'amplification' => 1.0,
        'backed_lookups' => 5,
      ], $totals),
    ], $overrides);
  }

}
