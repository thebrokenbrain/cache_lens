<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Unit;

use Drupal\Core\Cache\ApcuBackend;
use Drupal\Core\Cache\ChainedFastBackend;
use Drupal\Tests\UnitTestCase;
use Drupal\cache_lens\Cache\BackendProfile;
use Drupal\cache_lens\Cache\InstrumentedBackend;
use Drupal\cache_lens\Recorder\Recorder;
use Drupal\cache_lens\Report\CidRedactor;
use Drupal\cache_lens\Report\SampleAnalyzer;

/**
 * Tests the arithmetic behind the report.
 *
 * Every number the module publishes is produced here, from buffers built by
 * hand so that each rule can be stated on its own: what a bin costs, why a
 * redirect is not an answer, why the chained backend's own timestamp probe is
 * neither a read nor a hit, and how many round trips one logical lookup really
 * costs.
 *
 * Two properties are asserted repeatedly and deliberately. A figure is only
 * ever counted in one unit within a row, so a chained bin reports what the
 * caller asked for rather than the sum of what its tiers saw. And the summary
 * is derived from the table it summarises, so the two can never disagree on
 * screen.
 *
 * @coversDefaultClass \Drupal\cache_lens\Report\SampleAnalyzer
 * @group cache_lens
 */
final class SampleAnalyzerTest extends UnitTestCase {

  /**
   * The analyser under test.
   */
  private SampleAnalyzer $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->analyzer = new SampleAnalyzer(new CidRedactor());
  }

  /**
   * Round trips are summed per bin and for the request as a whole.
   *
   * @covers ::analyze
   */
  public function testRoundTripsAreTotalledPerBin(): void {
    $sample = $this->analyzer->analyze([
      'ops' => [
        $this->op(bin: 'render', locality: BackendProfile::DATABASE, roundTrips: 1),
        $this->op(bin: 'render', locality: BackendProfile::DATABASE, roundTrips: 1),
        $this->op(bin: 'render', op: 'getMultiple', locality: BackendProfile::DATABASE, requested: 1500, hits: 1200, roundTrips: 2),
        $this->op(bin: 'config', locality: BackendProfile::REMOTE, roundTrips: 1),
      ],
    ], $this->context());

    $render = $this->bin($sample, 'render');
    $config = $this->bin($sample, 'config');

    $this->assertSame(4, $render['round_trips']);
    $this->assertSame(4, $render['db']);
    $this->assertSame(0, $render['remote']);
    $this->assertSame(3, $render['ops']);
    $this->assertSame(BackendProfile::DATABASE, $render['locality']);

    $this->assertSame(1, $config['round_trips']);
    $this->assertSame(1, $config['remote']);
    $this->assertSame(BackendProfile::REMOTE, $config['locality']);

    $this->assertSame(5, $sample['totals']['round_trips']);
    $this->assertSame(4, $sample['totals']['db']);
    $this->assertSame(1, $sample['totals']['remote']);
    $this->assertSame(4, $sample['totals']['ops']);
  }

  /**
   * The busiest bin is listed first, because that is the one to act on.
   *
   * @covers ::analyze
   */
  public function testBinsAreOrderedByRoundTrips(): void {
    $sample = $this->analyzer->analyze([
      'ops' => [
        $this->op(bin: 'quiet', locality: BackendProfile::DATABASE, roundTrips: 1),
        $this->op(bin: 'busy', locality: BackendProfile::DATABASE, roundTrips: 9),
        $this->op(bin: 'middling', locality: BackendProfile::DATABASE, roundTrips: 4),
      ],
    ], $this->context());

    $this->assertSame(
      ['busy', 'middling', 'quiet'],
      array_column($sample['bins'], 'bin'),
    );
  }

  /**
   * The hit rate measures the reads that wanted data, and only those.
   *
   * VariationCache stores signposts to other cache IDs in the same bin it
   * stores data in, and a read that returns one has not answered anything: it
   * has produced another read to make. Counting a signpost as a hit flatters
   * the bin under investigation, but counting it as a miss is just as wrong,
   * because the cache did hold what was asked of it. It belongs in neither
   * side of the ratio, so both sides drop it and what remains is the share of
   * data reads that found data. A bin that resolved every redirect and then
   * found every entry was working perfectly and now says so.
   *
   * @covers ::analyze
   */
  public function testTheHitRateMeasuresOnlyReadsThatWantedData(): void {
    $sample = $this->analyzer->analyze([
      'ops' => [
        $this->op(bin: 'render', locality: BackendProfile::DATABASE, hits: 1, redirects: 1),
        $this->op(bin: 'render', locality: BackendProfile::DATABASE, hits: 1, redirects: 0),
      ],
    ], $this->context());

    $render = $this->bin($sample, 'render');

    $this->assertSame(2, $render['reads']);
    $this->assertSame(2, $render['hits']);
    $this->assertSame(1, $render['redirects']);
    $this->assertSame(100, $render['hit_rate']);

    $this->assertSame(1, $sample['totals']['redirects']);
    $this->assertSame(100, $sample['totals']['hit_rate']);
  }

  /**
   * A data read that found nothing is exactly what does lower the hit rate.
   *
   * @covers ::analyze
   */
  public function testMissedDataReadsLowerTheHitRate(): void {
    $sample = $this->analyzer->analyze([
      'ops' => [
        $this->op(bin: 'render', locality: BackendProfile::DATABASE, hits: 1, redirects: 1),
        $this->op(bin: 'render', locality: BackendProfile::DATABASE, hits: 1),
        $this->op(bin: 'render', locality: BackendProfile::DATABASE, hits: 0),
      ],
    ], $this->context());

    // One of the two reads that asked for data found it.
    $this->assertSame(50, $this->bin($sample, 'render')['hit_rate']);
  }

  /**
   * A bin nobody read has no hit rate rather than a hit rate of zero.
   *
   * @covers ::analyze
   */
  public function testWriteOnlyBinHasNoHitRate(): void {
    $sample = $this->analyzer->analyze([
      'ops' => [
        $this->op(bin: 'render', op: 'setMultiple', locality: BackendProfile::DATABASE, requested: 12, hits: 0, roundTrips: 1),
      ],
    ], $this->context());

    $render = $this->bin($sample, 'render');

    $this->assertSame(12, $render['writes']);
    $this->assertSame(0, $render['reads']);
    $this->assertNull($render['hit_rate']);
    $this->assertNull($sample['totals']['hit_rate']);
  }

  /**
   * A warm but useless fast tier is reported as such.
   *
   * A chained bin can find an entry in APCu, decide it predates the last write
   * to the bin, throw it away and fetch the same cache ID again from the
   * consistent backend. Both inner backends legitimately report a hit, so the
   * tier counts overshoot what the caller received. The difference is the point
   * of the whole exercise: it is how often the fast tier was warm and useless.
   *
   * @covers ::analyze
   */
  public function testStaleFastTierHitsAreReconciled(): void {
    $sample = $this->analyzer->analyze([
      'ops' => [
        $this->op(bin: 'bootstrap', tier: 'chain', locality: BackendProfile::CHAIN, hits: 1, roundTrips: 0, durationNs: 5_000_000),
        $this->op(bin: 'bootstrap', tier: 'l1', locality: BackendProfile::LOCAL, hits: 1, roundTrips: 0, durationNs: 1_000_000),
        $this->op(bin: 'bootstrap', tier: 'l2', locality: BackendProfile::REMOTE, hits: 1, roundTrips: 1, durationNs: 2_000_000),
      ],
    ], $this->context());

    $bootstrap = $this->bin($sample, 'bootstrap');

    $this->assertTrue($bootstrap['chained']);
    $this->assertSame(1, $bootstrap['l1_hits']);
    $this->assertSame(1, $bootstrap['l2_hits']);
    $this->assertSame(1, $bootstrap['chain_reads']);
    $this->assertSame(1, $bootstrap['chain_hits']);

    // Two tier hits for one delivered entry: the fast tier was thrown away.
    $this->assertSame(1, $bootstrap['l1_stale']);

    // What the bin reports is what the caller actually got.
    $this->assertSame(1, $bootstrap['reads']);
    $this->assertSame(1, $bootstrap['hits']);
    $this->assertSame(100, $bootstrap['hit_rate']);
  }

  /**
   * A fast tier serving everything leaves nothing to reconcile.
   *
   * @covers ::analyze
   */
  public function testHealthyChainedBinReportsNoStaleHits(): void {
    $sample = $this->analyzer->analyze([
      'ops' => [
        $this->op(bin: 'bootstrap', tier: 'chain', locality: BackendProfile::CHAIN, hits: 1, roundTrips: 0),
        $this->op(bin: 'bootstrap', tier: 'l1', locality: BackendProfile::LOCAL, hits: 1, roundTrips: 0),
      ],
    ], $this->context());

    $bootstrap = $this->bin($sample, 'bootstrap');

    $this->assertSame(0, $bootstrap['l1_stale']);
    $this->assertSame(1, $bootstrap['reads']);
    $this->assertSame(1, $bootstrap['hits']);
    $this->assertSame(0, $bootstrap['round_trips']);
  }

  /**
   * The chained backend's own timestamp probe is not a read of the bin.
   *
   * This is the exact sequence a warm chained read produces: core asks the
   * consistent tier for the bin's last write timestamp, reads the entry from
   * the fast tier, and hands it back. Scoring the probe as a hit on the
   * consistent tier made the arithmetic conclude that the fast tier's hit had
   * been discarded, so every site running a chained bin was told its fast tier
   * was wasted on every single request. The probe is real traffic and is
   * counted as such; it is simply not an answer to anything the page asked.
   *
   * @covers ::analyze
   *
   * @see \Drupal\Tests\cache_lens\Unit\InstrumentedBackendTest::testWarmChainedReadProbesOnceAndReadsTheFastTier()
   */
  public function testTheChainProbeIsNotCountedAsStaleFastTierHit(): void {
    $sample = $this->analyzer->analyze([
      'ops' => [
        $this->op(
          bin: 'bootstrap',
          op: InstrumentedBackend::CHAIN_PROBE,
          tier: 'l2',
          locality: BackendProfile::REMOTE,
          hits: 1,
          roundTrips: 1,
          durationNs: 2_000_000,
          cid: ChainedFastBackend::LAST_WRITE_TIMESTAMP_PREFIX . 'cache_bootstrap',
        ),
        $this->op(bin: 'bootstrap', op: 'getMultiple', tier: 'l1', locality: BackendProfile::LOCAL, hits: 1, roundTrips: 0, durationNs: 200_000),
        $this->op(bin: 'bootstrap', tier: 'chain', locality: BackendProfile::CHAIN, hits: 1, roundTrips: 0, durationNs: 3_000_000),
      ],
    ], $this->context());

    $bootstrap = $this->bin($sample, 'bootstrap');

    // The alarm this test exists to keep silent.
    $this->assertSame(0, $bootstrap['l1_stale']);

    // The probe is counted where it belongs and nowhere else.
    $this->assertSame(1, $bootstrap['probes']);
    $this->assertSame(1, $bootstrap['round_trips']);
    $this->assertSame(1, $bootstrap['remote']);
    $this->assertSame(2.2, $bootstrap['ms']);

    $this->assertSame(1, $bootstrap['reads']);
    $this->assertSame(1, $bootstrap['hits']);
    $this->assertSame(1, $bootstrap['l1_hits']);
    $this->assertSame(0, $bootstrap['l2_hits']);
    $this->assertSame(100, $bootstrap['hit_rate']);

    $this->assertSame(1, $sample['totals']['probes']);
    $this->assertSame(0, $sample['totals']['l1_stale']);
  }

  /**
   * The chain wrapper's time already contains its tiers, so it is not added.
   *
   * @covers ::analyze
   */
  public function testTheChainWrapperTimeIsNotCountedTwice(): void {
    $sample = $this->analyzer->analyze([
      'ops' => [
        $this->op(bin: 'bootstrap', tier: 'chain', locality: BackendProfile::CHAIN, hits: 1, roundTrips: 0, durationNs: 5_000_000),
        $this->op(bin: 'bootstrap', tier: 'l1', locality: BackendProfile::LOCAL, hits: 1, roundTrips: 0, durationNs: 1_000_000),
        $this->op(bin: 'bootstrap', tier: 'l2', locality: BackendProfile::REMOTE, hits: 1, roundTrips: 1, durationNs: 2_000_000),
      ],
    ], $this->context());

    // Only the two tiers contribute, to the bin and to the request alike.
    $this->assertSame(3.0, $this->bin($sample, 'bootstrap')['ms']);
    $this->assertSame(3.0, $sample['cache_ms']);
  }

  /**
   * The times in the bin table add up to the time in the summary.
   *
   * A reader who adds up a column and does not get the total shown above it
   * stops trusting the whole page, and rightly so. The chain wrapper is the
   * only operation whose duration is excluded, and it has to be excluded from
   * both sides of that identity rather than from the total alone.
   *
   * @covers ::analyze
   */
  public function testTheBinTimesAddUpToTheRequestTime(): void {
    $sample = $this->analyzer->analyze([
      'ops' => [
        $this->op(bin: 'render', locality: BackendProfile::DATABASE, durationNs: 1_500_000),
        $this->op(bin: 'bootstrap', tier: 'chain', locality: BackendProfile::CHAIN, hits: 1, roundTrips: 0, durationNs: 9_000_000),
        $this->op(bin: 'bootstrap', op: 'getMultiple', tier: 'l1', locality: BackendProfile::LOCAL, hits: 1, roundTrips: 0, durationNs: 500_000),
        $this->op(
          bin: 'bootstrap',
          op: InstrumentedBackend::CHAIN_PROBE,
          tier: 'l2',
          locality: BackendProfile::REMOTE,
          hits: 1,
          roundTrips: 1,
          durationNs: 2_000_000,
        ),
      ],
    ], $this->context());

    $this->assertSame(
      $sample['cache_ms'],
      array_sum(array_column($sample['bins'], 'ms')),
    );
    $this->assertSame(
      $sample['network_ms'],
      array_sum(array_column($sample['bins'], 'network_ms')),
    );
    $this->assertSame(
      $sample['local_ms'],
      array_sum(array_column($sample['bins'], 'local_ms')),
    );

    // The nine milliseconds the wrapper spent are the same milliseconds its
    // tiers spent, so they appear exactly once.
    $this->assertSame(4.0, $sample['cache_ms']);
    $this->assertSame(3.5, $sample['network_ms']);
    $this->assertSame(0.5, $sample['local_ms']);
  }

  /**
   * Every figure of a chained bin is taken from the wrapper.
   *
   * The wrapper is the only participant that knows what the caller asked for
   * and what it received; the tiers only know what they were asked in turn.
   * Reads and hits were always taken from it, but writes and redirects were
   * not, so a chained bin reported writing every entry twice over.
   *
   * @covers ::analyze
   */
  public function testEveryFigureOfTheChainedBinComesFromTheWrapper(): void {
    $sample = $this->analyzer->analyze([
      'ops' => [
        $this->op(bin: 'bootstrap', op: 'getMultiple', tier: 'chain', locality: BackendProfile::CHAIN, requested: 4, hits: 3, roundTrips: 0, redirects: 1),
        $this->op(bin: 'bootstrap', op: 'getMultiple', tier: 'l1', locality: BackendProfile::LOCAL, requested: 4, hits: 1, roundTrips: 0),
        $this->op(bin: 'bootstrap', op: 'getMultiple', tier: 'l2', locality: BackendProfile::REMOTE, requested: 3, hits: 2, roundTrips: 1, redirects: 1),
        $this->op(bin: 'bootstrap', op: 'setMultiple', tier: 'chain', locality: BackendProfile::CHAIN, requested: 2, hits: 0, roundTrips: 0),
        $this->op(bin: 'bootstrap', op: 'setMultiple', tier: 'l2', locality: BackendProfile::REMOTE, requested: 2, hits: 0, roundTrips: 2),
        $this->op(bin: 'bootstrap', op: 'setMultiple', tier: 'l1', locality: BackendProfile::LOCAL, requested: 2, hits: 0, roundTrips: 0),
      ],
    ], $this->context());

    $bootstrap = $this->bin($sample, 'bootstrap');

    // Four cache IDs were asked for and three came back, once, not once per
    // tier that happened to see them.
    $this->assertSame(4, $bootstrap['reads']);
    $this->assertSame(3, $bootstrap['hits']);
    $this->assertSame(1, $bootstrap['redirects']);

    // Two entries were written, whatever the two tiers each did about it.
    $this->assertSame(2, $bootstrap['writes']);

    // The round trips, by contrast, are exactly what the tiers really cost.
    $this->assertSame(3, $bootstrap['round_trips']);
    $this->assertSame(67, $bootstrap['hit_rate']);
  }

  /**
   * A bin read from two tiers is reported as spanning both.
   *
   * @covers ::analyze
   */
  public function testChainedBinReportsMixedLocality(): void {
    $sample = $this->analyzer->analyze([
      'ops' => [
        $this->op(bin: 'bootstrap', tier: 'chain', locality: BackendProfile::CHAIN, hits: 1),
        $this->op(bin: 'bootstrap', tier: 'l1', locality: BackendProfile::LOCAL, hits: 0),
        $this->op(bin: 'bootstrap', tier: 'l2', locality: BackendProfile::REMOTE, hits: 1, roundTrips: 1),
      ],
    ], $this->context());

    $this->assertSame('mixed', $this->bin($sample, 'bootstrap')['locality']);
  }

  /**
   * Amplification is the read trips of the lookups that performed any.
   *
   * This is the number the module exists to produce. Two hundred and eighty
   * nine gets is not a finding; ninety four lookups costing three trips each
   * is. Two kinds of lookup are kept out of it. A lookup served from a memory
   * backed variation cache reached no backend at all, and averaging it in drags
   * the figure below one until an expensive redirect chain looks cheap. And a
   * write is not an answer to a question, so its trips belong in the write
   * column rather than in the cost of a read.
   *
   * @covers ::analyze
   */
  public function testAmplificationCountsTheReadTripsOfLookupsThatRead(): void {
    $sample = $this->analyzer->analyze([
      'lookups' => [
        $this->lookup(keys: 'block:branding', contexts: ['theme'], hit: TRUE, durationNs: 4_000_000),
        $this->lookup(keys: 'block:menu', contexts: ['user.permissions'], hit: FALSE),
        $this->lookup(keys: 'block:footer', hit: TRUE),
        $this->lookup(keys: 'block:sidebar', op: 'set'),
      ],
      'ops' => [
        $this->op(bin: 'render', locality: BackendProfile::DATABASE, hits: 1, redirects: 1, lookup: 0),
        $this->op(bin: 'render', locality: BackendProfile::DATABASE, hits: 1, redirects: 1, lookup: 0),
        $this->op(bin: 'render', op: 'set', locality: BackendProfile::DATABASE, lookup: 0),
        $this->op(bin: 'render', locality: BackendProfile::DATABASE, hits: 0, lookup: 1),
        $this->op(bin: 'render', op: 'setMultiple', locality: BackendProfile::DATABASE, requested: 40, hits: 0, roundTrips: 5, lookup: 3),
      ],
    ], $this->context());

    $this->assertSame(4, $sample['totals']['lookups']);

    // Three read trips, across the two lookups that read anything.
    $this->assertSame(1.5, $sample['totals']['amplification']);
    $this->assertSame(2, $sample['totals']['backed_lookups']);
    $this->assertSame(2, $sample['totals']['free_lookups']);

    $this->assertSame(3, $sample['lookups'][0]['round_trips']);
    $this->assertSame(2, $sample['lookups'][0]['read_trips']);
    $this->assertSame(1, $sample['lookups'][0]['write_trips']);
    $this->assertSame(2, $sample['lookups'][0]['reads']);
    $this->assertSame(1, $sample['lookups'][0]['writes']);
    $this->assertSame(2, $sample['lookups'][0]['redirect_steps']);
    $this->assertTrue($sample['lookups'][0]['hit']);
    $this->assertSame(4.0, $sample['lookups'][0]['ms']);

    $this->assertSame(1, $sample['lookups'][1]['round_trips']);
    $this->assertFalse($sample['lookups'][1]['hit']);

    // The lookup that only wrote is still reported, with its trips attributed
    // to the write path where they cannot inflate the read figure.
    $this->assertSame(5, $sample['lookups'][3]['write_trips']);
    $this->assertSame(0, $sample['lookups'][3]['read_trips']);

    $this->assertSame(4, $this->bin($sample, 'render')['lookups']);
  }

  /**
   * A request with no logical lookups reports no amplification at all.
   *
   * @covers ::analyze
   */
  public function testAmplificationIsAbsentWithoutLookups(): void {
    $sample = $this->analyzer->analyze([
      'ops' => [$this->op(bin: 'render', locality: BackendProfile::DATABASE)],
    ], $this->context());

    $this->assertSame(0, $sample['totals']['lookups']);
    $this->assertNull($sample['totals']['amplification']);
    $this->assertSame([], $sample['lookups']);
    $this->assertSame([], $sample['hot_lookups']);
  }

  /**
   * The chain wrapper is not charged to the lookup its tiers served.
   *
   * Three backend operations reach the recorder for one chained read, but only
   * two of them happened: the third is the wrapper reporting the outcome of the
   * other two. Counting it would inflate every lookup on a chained bin.
   *
   * @covers ::analyze
   */
  public function testChainOperationsAreExcludedFromLookupAttribution(): void {
    $sample = $this->analyzer->analyze([
      'lookups' => [$this->lookup(bin: 'bootstrap', keys: 'container')],
      'ops' => [
        $this->op(bin: 'bootstrap', tier: 'chain', locality: BackendProfile::CHAIN, hits: 1, roundTrips: 0, lookup: 0),
        $this->op(bin: 'bootstrap', tier: 'l1', locality: BackendProfile::LOCAL, hits: 0, roundTrips: 0, lookup: 0),
        $this->op(bin: 'bootstrap', tier: 'l2', locality: BackendProfile::REMOTE, hits: 1, roundTrips: 1, lookup: 0),
      ],
    ], $this->context());

    $this->assertSame(1, $sample['lookups'][0]['round_trips']);
    $this->assertSame(2, $sample['lookups'][0]['reads']);
    $this->assertSame(1.0, $sample['totals']['amplification']);
  }

  /**
   * A lookup owns the traffic of its own bin and no other.
   *
   * Rendering an element can trigger a configuration read, an entity load and
   * a cache tag check, all while the lookup is open. Those are the cost of
   * whatever asked for them, and charging them to the element would send a
   * reader optimising a block that is innocent.
   *
   * @covers ::analyze
   */
  public function testLookupsOnlyOwnTheTrafficOfTheirOwnBin(): void {
    $sample = $this->analyzer->analyze([
      'lookups' => [$this->lookup(bin: 'render', keys: 'block:menu')],
      'ops' => [
        $this->op(bin: 'render', locality: BackendProfile::DATABASE, roundTrips: 1, lookup: 0),
        $this->op(bin: 'config', locality: BackendProfile::REMOTE, roundTrips: 4, lookup: 0),
      ],
    ], $this->context());

    $this->assertSame(1, $sample['lookups'][0]['round_trips']);
    $this->assertSame(1, $sample['lookups'][0]['reads']);
    $this->assertSame(1.0, $sample['totals']['amplification']);

    // The configuration traffic is still reported; it is simply reported as
    // the configuration bin's, where it happened.
    $this->assertSame(4, $this->bin($sample, 'config')['round_trips']);
    $this->assertSame(0, $this->bin($sample, 'config')['lookups']);
  }

  /**
   * Repeated lookups of the same element are collected into one row.
   *
   * @covers ::analyze
   */
  public function testRepeatedLookupsAreGroupedIntoHotElements(): void {
    $sample = $this->analyzer->analyze([
      'lookups' => [
        $this->lookup(keys: 'block:menu', contexts: ['user.permissions'], hit: TRUE),
        $this->lookup(keys: 'block:menu', contexts: ['user.permissions'], hit: FALSE),
        $this->lookup(keys: 'block:branding', contexts: ['theme'], hit: TRUE),
      ],
      'ops' => [
        $this->op(bin: 'render', locality: BackendProfile::DATABASE, roundTrips: 2, lookup: 0),
        $this->op(bin: 'render', locality: BackendProfile::DATABASE, roundTrips: 2, lookup: 1),
        $this->op(bin: 'render', locality: BackendProfile::DATABASE, roundTrips: 1, lookup: 2),
      ],
    ], $this->context());

    $hottest = $sample['hot_lookups'][0];

    $this->assertSame('block:menu', $hottest['keys']);
    $this->assertSame(2, $hottest['count']);
    $this->assertSame(4, $hottest['round_trips']);
    $this->assertSame(1, $hottest['hits']);
    $this->assertSame(2.0, $hottest['amplification']);

    $this->assertSame(
      [
        ['context' => 'user.permissions', 'lookups' => 2, 'elements' => 1],
        ['context' => 'theme', 'lookups' => 1, 'elements' => 1],
      ],
      $sample['contexts'],
    );
  }

  /**
   * Cache IDs are redacted before they are ever stored.
   *
   * @covers ::analyze
   */
  public function testStoredCacheIdsAreRedacted(): void {
    $sample = $this->analyzer->analyze([
      'lookups' => [$this->lookup(keys: 'block:menu:[user.permissions]=abcdef0123')],
      'ops' => [
        $this->op(bin: 'render', locality: BackendProfile::DATABASE, cid: 'render:[ip]=203.0.113.9', lookup: 0),
        $this->op(bin: 'page', locality: BackendProfile::DATABASE, cid: 'https://example.com/reset?token=s3cr3t'),
      ],
    ], $this->context());

    $this->assertStringNotContainsString('203.0.113.9', $sample['operations'][0]['cid']);
    $this->assertStringNotContainsString('s3cr3t', $sample['operations'][1]['cid']);
    $this->assertStringNotContainsString('abcdef0123', $sample['lookups'][0]['keys']);
  }

  /**
   * A bin names the backend that served it, and says when that is a guess.
   *
   * A round trip figure means nothing without the backend it was counted
   * against: four hundred trips is a catastrophe on Redis and a rounding error
   * on APCu. Where the count could not be verified the bin says so, rather than
   * presenting a pessimistic guess in the same typeface as a measurement.
   *
   * @covers ::analyze
   */
  public function testTheBinNamesTheBackendThatServedIt(): void {
    $sample = $this->analyzer->analyze([
      'backends' => [
        $this->backend(bin: 'render', class: 'Drupal\redis\Cache\PhpRedis', label: 'Redis (phpredis)', locality: BackendProfile::REMOTE),
        $this->backend(bin: 'bootstrap', tier: 'chain', class: ChainedFastBackend::class, label: 'Two tiers', locality: BackendProfile::CHAIN),
        $this->backend(bin: 'bootstrap', tier: 'l1', class: ApcuBackend::class, label: 'APCu (this process)', locality: BackendProfile::LOCAL),
        $this->backend(bin: 'bootstrap', tier: 'l2', class: 'Drupal\redis\Cache\PhpRedis', label: 'Redis (phpredis)', locality: BackendProfile::REMOTE),
        $this->backend(bin: 'page', class: 'Drupal\somewhere\Cache\FancyBackend', label: 'FancyBackend', locality: BackendProfile::UNKNOWN, estimated: TRUE),
      ],
      'ops' => [
        $this->op(bin: 'render', locality: BackendProfile::REMOTE, roundTrips: 1),
        $this->op(bin: 'bootstrap', tier: 'chain', locality: BackendProfile::CHAIN, hits: 1, roundTrips: 0),
        $this->op(bin: 'bootstrap', tier: 'l1', locality: BackendProfile::LOCAL, hits: 1, roundTrips: 0),
        $this->op(bin: 'page', locality: BackendProfile::UNKNOWN, roundTrips: 1),
      ],
    ], $this->context());

    $render = $this->bin($sample, 'render');
    $this->assertSame('Redis (phpredis)', $render['backend']);
    $this->assertSame('Drupal\redis\Cache\PhpRedis', $render['backend_class']);
    $this->assertFalse($render['estimated']);
    $this->assertArrayNotHasKey('tiers', $render);

    // A chained bin is described by the consistent backend behind it, with
    // both tiers named, because "chained" alone says nothing about the cost.
    $bootstrap = $this->bin($sample, 'bootstrap');
    $this->assertSame('Redis (phpredis)', $bootstrap['backend']);
    $this->assertSame([
      'l1' => 'APCu (this process)',
      'l2' => 'Redis (phpredis)',
    ], $bootstrap['tiers']);

    $this->assertTrue($this->bin($sample, 'page')['estimated']);
    $this->assertTrue($sample['totals']['estimated']);
  }

  /**
   * The summary is the bin table added up, so the two cannot disagree.
   *
   * Deriving the totals a second time from the raw operations is how a report
   * ends up showing a total that no column adds up to, and a reader who spots
   * that stops believing the rest of the page.
   *
   * @covers ::analyze
   */
  public function testTheTotalsAreRebuiltFromTheBins(): void {
    $sample = $this->analyzer->analyze([
      'ops' => [
        $this->op(bin: 'render', op: 'getMultiple', locality: BackendProfile::DATABASE, requested: 30, hits: 20, roundTrips: 1, redirects: 3),
        $this->op(bin: 'render', op: 'setMultiple', locality: BackendProfile::DATABASE, requested: 10, hits: 0, roundTrips: 1),
        $this->op(bin: 'bootstrap', op: 'getMultiple', tier: 'chain', locality: BackendProfile::CHAIN, requested: 5, hits: 4, roundTrips: 0),
        $this->op(bin: 'bootstrap', op: 'getMultiple', tier: 'l1', locality: BackendProfile::LOCAL, requested: 5, hits: 3, roundTrips: 0),
        $this->op(
          bin: 'bootstrap',
          op: InstrumentedBackend::CHAIN_PROBE,
          tier: 'l2',
          locality: BackendProfile::REMOTE,
          hits: 1,
          roundTrips: 1,
        ),
        $this->op(bin: 'bootstrap', op: 'getMultiple', tier: 'l2', locality: BackendProfile::REMOTE, requested: 2, hits: 1, roundTrips: 1),
      ],
    ], $this->context());

    foreach ($this->summedCounters() as $counter) {
      $this->assertSame(
        array_sum(array_column($sample['bins'], $counter)),
        $sample['totals'][$counter],
        sprintf('The "%s" column adds up to the total shown for it.', $counter),
      );
    }
  }

  /**
   * Provides the counters the summary claims to be a sum of.
   *
   * @return array<int, string>
   *   The counter names shared by a bin row and the request totals.
   */
  private function summedCounters(): array {
    return [
      'ops',
      'reads',
      'hits',
      'redirects',
      'writes',
      'round_trips',
      'remote',
      'db',
      'local',
      'l1_hits',
      'l2_hits',
      'l1_stale',
      'probes',
    ];
  }

  /**
   * The analyser produces figures and leaves the commentary to the report.
   *
   * Notes are a presentation decision: what counts as worth warning about
   * depends on the core branch, on the backend and on what the reader is
   * looking at, none of which is the arithmetic's business. Generating them
   * here made the analyser the only place that knew both, and made every
   * assertion about a number depend on the wording of a sentence.
   *
   * @covers ::analyze
   */
  public function testTheAnalyzerProducesNoNotes(): void {
    $sample = $this->analyzer->analyze([
      'ops' => [
        // A buffer with everything the old note generator had opinions about:
        // redirects, an unread fast tier and an unverifiable backend.
        $this->op(bin: 'render', locality: BackendProfile::UNKNOWN, hits: 1, redirects: 1),
        $this->op(bin: 'bootstrap', tier: 'chain', locality: BackendProfile::CHAIN, hits: 1),
        $this->op(bin: 'bootstrap', tier: 'l2', locality: BackendProfile::REMOTE, hits: 1, roundTrips: 1),
      ],
    ], $this->context());

    $this->assertSame([], $sample['notes']);
  }

  /**
   * Checksum activity is reported next to the bins it was charged to.
   *
   * @covers ::analyze
   */
  public function testChecksumActivityIsCarriedThrough(): void {
    $sample = $this->analyzer->analyze([
      'ops' => [$this->op(bin: 'render', locality: BackendProfile::DATABASE)],
      'checksums' => ['count' => 4, 'tags' => 11, 'duration' => 2_500_000, 'queries' => 2],
    ], $this->context(['checksum_provider' => 'Drupal\Core\Cache\DatabaseCacheTagsChecksum']));

    $this->assertSame([
      'count' => 4,
      'tags' => 11,
      'queries' => 2,
      'ms' => 2.5,
      'provider' => 'Drupal\Core\Cache\DatabaseCacheTagsChecksum',
    ], $sample['checksums']);
  }

  /**
   * A truncated buffer is reported as truncated rather than as a small request.
   *
   * @covers ::analyze
   */
  public function testTruncationAndFailuresAreCarriedThrough(): void {
    $sample = $this->analyzer->analyze([
      'ops' => [$this->op(bin: 'render', locality: BackendProfile::DATABASE)],
      'truncated' => TRUE,
      'failures' => 7,
    ], $this->context());

    $this->assertTrue($sample['truncated']);
    $this->assertSame(7, $sample['failures']);
  }

  /**
   * What the server says it did is reported next to what the module counted.
   *
   * The two figures are not the same unit and are not meant to match: a
   * pipelined read is several commands in one trip, so commands will normally
   * exceed trips. What the pair is for is the case that no derived figure can
   * ever catch on its own — traffic the module never saw at all, from a backend
   * whose profile is wrong or from code that reaches the server behind Drupal's
   * cache API. The reading is also carried with the caveat it was taken under,
   * because a server with other clients connected makes the difference an upper
   * bound rather than a measurement, and a figure presented without that is a
   * figure the reader will act on wrongly.
   *
   * @covers ::analyze
   */
  public function testTheServerReadingIsReportedAgainstWhatWasCounted(): void {
    $sample = $this->analyzer->analyze([
      'ops' => [
        $this->op(bin: 'render', op: 'getMultiple', locality: BackendProfile::REMOTE, requested: 30, hits: 20, roundTrips: 3),
        $this->op(bin: 'config', locality: BackendProfile::REMOTE, roundTrips: 2),
        // Traffic that never left this process cannot appear in a reading
        // taken from the server, so it must not be counted against it either.
        $this->op(bin: 'bootstrap', tier: 'l1', locality: BackendProfile::LOCAL, hits: 1, roundTrips: 0),
        $this->op(bin: 'page', locality: BackendProfile::DATABASE, roundTrips: 4),
      ],
      'verification' => $this->verification(commands: 12, byCommand: ['mget' => 7, 'get' => 5]),
    ], $this->context());

    $verification = $sample['verification'];

    $this->assertSame('Redis', $verification['server']);
    $this->assertSame(12, $verification['commands']);

    // The module's own figure is the remote round trips it counted, which is
    // the only part of the request the server could have seen.
    $this->assertSame(5, $sample['totals']['remote']);
    $this->assertSame(5, $verification['counted']);

    $this->assertSame(7, $verification['unexplained']);
    $this->assertTrue($verification['isolated']);
    $this->assertSame(1, $verification['clients']);
    $this->assertSame(['mget' => 7, 'get' => 5], $verification['by_command']);
  }

  /**
   * A server reporting fewer commands than trips is clamped, not negated.
   *
   * A shared connection, a reading polluted by a neighbour or simply a counter
   * that reset under the module produce a difference smaller than the trips
   * counted. "Minus four commands nobody can explain" is not a finding, it is a
   * bug on screen, and it would discredit the figure next to it.
   *
   * @covers ::analyze
   */
  public function testUnexplainedCommandsNeverGoNegative(): void {
    $sample = $this->analyzer->analyze([
      'ops' => [
        $this->op(bin: 'render', op: 'getMultiple', locality: BackendProfile::REMOTE, requested: 30, hits: 20, roundTrips: 9),
      ],
      'verification' => $this->verification(commands: 2, byCommand: ['mget' => 2]),
    ], $this->context());

    $this->assertSame(9, $sample['verification']['counted']);
    $this->assertSame(2, $sample['verification']['commands']);
    $this->assertSame(0, $sample['verification']['unexplained']);
  }

  /**
   * The breakdown is trimmed to the commands worth reading.
   *
   * @covers ::analyze
   */
  public function testTheCommandBreakdownIsBounded(): void {
    $byCommand = [];
    for ($i = 0; $i < 20; $i++) {
      $byCommand['cmd' . $i] = 100 - $i;
    }

    $sample = $this->analyzer->analyze([
      'ops' => [$this->op(bin: 'render', locality: BackendProfile::REMOTE)],
      'verification' => $this->verification(commands: array_sum($byCommand), byCommand: $byCommand),
    ], $this->context());

    $breakdown = $sample['verification']['by_command'];

    $this->assertCount(12, $breakdown);

    // The busiest commands are the ones kept, and they keep their names.
    $this->assertSame('cmd0', array_key_first($breakdown));
    $this->assertSame(89, $breakdown['cmd11']);
    $this->assertArrayNotHasKey('cmd12', $breakdown);
  }

  /**
   * A request nobody could take a reading for is not verified at all.
   *
   * Most requests are in this position: no Redis, no connection open by the
   * time the first bin registered, or verification turned off. The sample says
   * so rather than reporting a comparison against a reading it never had.
   *
   * @covers ::analyze
   */
  public function testAnUnverifiedRequestCarriesNoVerification(): void {
    $sample = $this->analyzer->analyze([
      'ops' => [$this->op(bin: 'render', locality: BackendProfile::REMOTE, roundTrips: 3)],
    ], $this->context());

    $this->assertNull($sample['verification']);
  }

  /**
   * A batched lookup costs what it cost, spread over what it answered.
   *
   * Drupal 11 asks for several render cache fragments in one call. The
   * recorder can only attribute that call's operations to whichever member was
   * innermost, so left alone one fragment carries every round trip and the
   * rest carry none. The visible consequence was in the figure that matters:
   * amplification divided the batch's trips by one backed lookup instead of by
   * the six it really answered, reporting three trips per fragment where the
   * true figure was well under two.
   *
   * @covers ::analyze
   */
  public function testBatchedLookupsSpreadTheirCostOverTheirMembers(): void {
    // Six fragments answered by one call that cost twelve round trips.
    $lookups = [];
    for ($i = 0; $i < 6; $i++) {
      $lookups[] = $this->lookup(keys: 'fragment_' . $i, batch: 0);
    }

    $sample = $this->analyzer->analyze([
      'ops' => [
        $this->op(
          bin: 'render',
          op: 'getMultiple',
          locality: BackendProfile::REMOTE,
          requested: 6,
          hits: 6,
          roundTrips: 12,
          // Recorded against the innermost member, which is the last one.
          lookup: 5,
        ),
      ],
      'lookups' => $lookups,
    ], $this->context());

    $totals = $sample['totals'];

    // Every member is a lookup that reached a backend, not just the one the
    // operation happened to be recorded against.
    $this->assertSame(6, $totals['lookups']);
    $this->assertSame(6, $totals['backed_lookups']);
    $this->assertSame(0, $totals['free_lookups']);

    // Twelve trips over six fragments is two each, not twelve.
    $this->assertSame(2.0, $totals['amplification']);

    // Nothing was invented and nothing was lost: the spread still adds up to
    // what was recorded.
    $this->assertSame(12, array_sum(array_column($sample['lookups'], 'read_trips')));

    // And each fragment is named, so the table can be acted on.
    $this->assertSame(
      ['fragment_0', 'fragment_1', 'fragment_2', 'fragment_3', 'fragment_4', 'fragment_5'],
      array_column($sample['lookups'], 'keys'),
    );
  }

  /**
   * A remainder that will not divide evenly is handed out, never dropped.
   *
   * @covers ::analyze
   */
  public function testBatchesWithAnUnevenCostLoseNothing(): void {
    $lookups = [
      $this->lookup(keys: 'a', batch: 0),
      $this->lookup(keys: 'b', batch: 0),
      $this->lookup(keys: 'c', batch: 0),
    ];

    $sample = $this->analyzer->analyze([
      'ops' => [
        $this->op(
          bin: 'render',
          op: 'getMultiple',
          locality: BackendProfile::REMOTE,
          requested: 3,
          hits: 3,
          roundTrips: 7,
          lookup: 2,
        ),
      ],
      'lookups' => $lookups,
    ], $this->context());

    $trips = array_column($sample['lookups'], 'read_trips');

    $this->assertSame(7, array_sum($trips));
    // Seven over three: two of them take three, the last takes two.
    $this->assertSame([3, 2, 2], $trips);
  }

  /**
   * The unmeasurable part of the request is stated, not hidden.
   *
   * @covers ::analyze
   */
  public function testTheRequestMetadataSurvivesAnalysis(): void {
    $sample = $this->analyzer->analyze([
      'ops' => [$this->op(bin: 'render', locality: BackendProfile::DATABASE, durationNs: 20_000_000)],
    ], $this->context([
      'id' => 'abc123',
      'path' => '/node/1',
      'route' => 'entity.node.canonical',
      'status' => 200,
      'uid' => 3,
      'authenticated' => TRUE,
      'wall_ms' => 120.0,
      'cpu_ms' => 42.5,
    ]));

    $this->assertSame('abc123', $sample['id']);
    $this->assertSame('/node/1', $sample['path']);
    $this->assertSame('entity.node.canonical', $sample['route']);
    $this->assertSame(200, $sample['status']);
    $this->assertSame(3, $sample['uid']);
    $this->assertTrue($sample['authenticated']);
    $this->assertSame(120.0, $sample['wall_ms']);
    $this->assertSame(20.0, $sample['cache_ms']);
    $this->assertSame(42.5, $sample['cpu_ms']);
    $this->assertSame(100.0, $sample['unaccounted_ms']);
  }

  /**
   * Builds one recorded operation in the recorder's positional layout.
   *
   * @param string $bin
   *   The cache bin name.
   * @param string $op
   *   The operation name.
   * @param string $tier
   *   The chained tier: "l1", "l2", "chain" or an empty string.
   * @param string $locality
   *   One of the locality constants.
   * @param int $requested
   *   How many cache IDs the operation asked for.
   * @param int $hits
   *   How many cache IDs came back.
   * @param int $roundTrips
   *   How many times the process left.
   * @param int $durationNs
   *   The wall time in nanoseconds.
   * @param string $cid
   *   A representative cache ID.
   * @param int $lookup
   *   The lookup this operation belongs to, or -1 for none.
   * @param int $redirects
   *   How many returned entries were cache redirects.
   *
   * @return array
   *   The operation, in the layout the recorder produces.
   */
  private function op(
    string $bin = 'render',
    string $op = 'get',
    string $tier = '',
    string $locality = BackendProfile::UNKNOWN,
    int $requested = 1,
    int $hits = 1,
    int $roundTrips = 1,
    int $durationNs = 0,
    string $cid = 'cid',
    int $lookup = -1,
    int $redirects = 0,
  ): array {
    return [
      Recorder::OP_BIN => $bin,
      Recorder::OP_NAME => $op,
      Recorder::OP_TIER => $tier,
      Recorder::OP_LOCALITY => $locality,
      Recorder::OP_REQUESTED => $requested,
      Recorder::OP_HITS => $hits,
      Recorder::OP_ROUND_TRIPS => $roundTrips,
      Recorder::OP_DURATION => $durationNs,
      Recorder::OP_CID => $cid,
      Recorder::OP_LOOKUP => $lookup,
      Recorder::OP_REDIRECTS => $redirects,
    ];
  }

  /**
   * Builds one registered backend, as the recorder hands it over.
   *
   * @param string $bin
   *   The cache bin name.
   * @param string $tier
   *   The chained tier: "l1", "l2", "chain" or an empty string.
   * @param string $class
   *   The concrete backend class.
   * @param string $label
   *   The name shown for the backend.
   * @param string $locality
   *   One of the locality constants.
   * @param bool $estimated
   *   Whether the round trips counted against it are a guess.
   *
   * @return array
   *   The backend description.
   */
  private function backend(
    string $bin = 'render',
    string $tier = '',
    string $class = 'Drupal\Core\Cache\DatabaseBackend',
    string $label = 'Site database',
    string $locality = BackendProfile::DATABASE,
    bool $estimated = FALSE,
  ): array {
    return [
      'bin' => $bin,
      'tier' => $tier,
      'class' => $class,
      'label' => $label,
      'locality' => $locality,
      'estimated' => $estimated,
    ];
  }

  /**
   * Builds one recorded lookup in the recorder's positional layout.
   *
   * @param string $bin
   *   The cache bin name.
   * @param string $keys
   *   The cache keys, already joined as the recorder joins them.
   * @param array $contexts
   *   The cache contexts declared for the element.
   * @param string $op
   *   The logical operation name.
   * @param bool $hit
   *   Whether the lookup returned data.
   * @param int $durationNs
   *   The wall time of the whole lookup in nanoseconds.
   * @param int $batch
   *   The batch this lookup was answered as part of, or -1 when it stands
   *   alone.
   *
   * @return array
   *   The lookup, in the layout the recorder produces.
   */
  private function lookup(
    string $bin = 'render',
    string $keys = 'element',
    array $contexts = [],
    string $op = 'get',
    bool $hit = FALSE,
    int $durationNs = 0,
    int $batch = -1,
  ): array {
    return [
      Recorder::LOOKUP_BIN => $bin,
      Recorder::LOOKUP_KEYS => $keys,
      Recorder::LOOKUP_CONTEXTS => $contexts,
      Recorder::LOOKUP_OP => $op,
      Recorder::LOOKUP_HIT => $hit,
      Recorder::LOOKUP_DURATION => $durationNs,
      Recorder::LOOKUP_BATCH => $batch,
    ];
  }

  /**
   * Builds one probe reading, as the recorder hands it over.
   *
   * @param int $commands
   *   How many commands the server reported executing, already reduced to the
   *   difference between the two readings.
   * @param array<string, int> $byCommand
   *   The difference per command name, busiest first.
   * @param bool $isolated
   *   Whether nothing but this request could have contributed to the figure.
   * @param int $clients
   *   How many clients were connected to the server.
   * @param string $server
   *   The name of the server that was asked.
   *
   * @return array
   *   The reading, in the shape the recorder produces.
   */
  private function verification(
    int $commands,
    array $byCommand = [],
    bool $isolated = TRUE,
    int $clients = 1,
    string $server = 'Redis',
  ): array {
    return [
      'server' => $server,
      'commands' => $commands,
      'by_command' => $byCommand,
      'isolated' => $isolated,
      'clients' => $clients,
    ];
  }

  /**
   * Builds the request metadata that goes with a buffer.
   *
   * @param array $overrides
   *   Values to override in the default context.
   *
   * @return array
   *   The request context for the analyser.
   */
  private function context(array $overrides = []): array {
    return $overrides + [
      'id' => 'sample',
      'time' => 1700000000.0,
      'path' => '/',
      'route' => '<front>',
      'method' => 'GET',
      'status' => 200,
      'uid' => 0,
      'authenticated' => FALSE,
      'core_version' => '10.6.15',
      'core_major' => 10,
      'wall_ms' => 0.0,
      'cpu_ms' => NULL,
      'checksum_provider' => '',
    ];
  }

  /**
   * Finds one bin in an analysed sample.
   *
   * @param array $sample
   *   The analysed sample.
   * @param string $name
   *   The bin name.
   *
   * @return array
   *   The bin's figures.
   */
  private function bin(array $sample, string $name): array {
    foreach ($sample['bins'] as $bin) {
      if ($bin['bin'] === $name) {
        return $bin;
      }
    }

    $this->fail(sprintf('The analysed sample has no bin named "%s".', $name));
  }

}
