<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Unit;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheRedirect;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\ChainedFastBackend;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\cache_lens\Support\ArrayBackend;
use Drupal\Tests\cache_lens\Support\RecordingRecorder;
use Drupal\Tests\cache_lens\Support\ValidatingBackend;
use Drupal\cache_lens\Cache\BackendProfile;
use Drupal\cache_lens\Cache\InstrumentedBackend;

/**
 * Tests what the wrapper says happened, as opposed to what happened.
 *
 * Every figure in the report is a retelling of these calls, so a wrapper that
 * mislabels an operation produces a report that is wrong in a way no later
 * arithmetic can repair. Two mislabellings are worth a test each, because both
 * were made.
 *
 * The first is the chained backend's last-write timestamp. Core fetches it from
 * the consistent tier on every request that reads a chained bin. It is Drupal
 * asking itself a question, not the page asking for data, and recording it as
 * an ordinary read made every chained bin look as though its fast tier had been
 * warm and thrown away.
 *
 * The second is what counts as finding something. A missing key is FALSE from
 * every backend core ships and NULL from redis, so "not FALSE" scored every
 * miss on a redis-backed timestamp as a hit.
 *
 * @coversDefaultClass \Drupal\cache_lens\Cache\InstrumentedBackend
 * @group cache_lens
 */
final class InstrumentedBackendTest extends UnitTestCase {

  /**
   * The bin these tests measure.
   */
  private const BIN = 'bootstrap';

  /**
   * The recorder collecting what the wrapper reports.
   */
  private RecordingRecorder $recorder;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->recorder = new RecordingRecorder();
  }

  /**
   * The timestamp probe is recorded as a probe and not as a read.
   *
   * @covers ::get
   */
  public function testTheTimestampProbeIsNamedAsSuch(): void {
    $backend = new InstrumentedBackend(new ArrayBackend(), self::BIN, $this->recorder, 'l2');

    $backend->get($this->timestampCid());

    $this->assertSame(InstrumentedBackend::CHAIN_PROBE, $this->recorder->getLastOperation()['op']);
  }

  /**
   * Stamping the timestamp after a write is neither a write nor a read.
   *
   * It carries its own operation name rather than sharing the read probe's.
   * Once recorded the two are identical — one key, no hits — so a report that
   * could not tell them apart described the stamp as a read that found
   * nothing, and coloured it as a miss.
   *
   * @covers ::set
   */
  public function testWritingTheTimestampIsRecordedAsItsOwnOperation(): void {
    $backend = new InstrumentedBackend(new ArrayBackend(), self::BIN, $this->recorder, 'l2');

    $backend->set($this->timestampCid(), 1234.5);

    $this->assertSame(InstrumentedBackend::CHAIN_STAMP, $this->recorder->getLastOperation()['op']);
    $this->assertNotSame(InstrumentedBackend::CHAIN_PROBE, InstrumentedBackend::CHAIN_STAMP);
  }

  /**
   * The time spent validating tags is not charged to the bin as well.
   *
   * A backend validates the tags of everything it just read, from inside the
   * call this wrapper is timing, and that validation is already reported on
   * its own as the "cache tags" row. Leaving it in charged the same
   * milliseconds twice and made the headline "time in cache" the sum of both:
   * measured on a real page it inflated the figure by five to six per cent,
   * and by more on the very setup the module warns about, where each
   * validation is a database query.
   *
   * @covers ::get
   */
  public function testTagValidationTimeIsNotChargedToTheBinAsWell(): void {
    $backend = new InstrumentedBackend(
      new ValidatingBackend($this->recorder, 4_000_000),
      self::BIN,
      $this->recorder,
    );

    $backend->get('anything');

    $operation = $this->recorder->getLastOperation();

    // The inner backend slept nothing but told the recorder it had spent four
    // milliseconds validating, so whatever the wrapper measured, that much has
    // to have come back off.
    $this->assertSame(
      0,
      $operation['duration_ns'],
      'The operation kept time that belongs to the tag validation inside it.',
    );
  }

  /**
   * Any other cache ID on the same tier is an ordinary read.
   *
   * @covers ::get
   */
  public function testOrdinaryReadsOnTheConsistentTierAreStillReads(): void {
    $backend = new InstrumentedBackend(new ArrayBackend(), self::BIN, $this->recorder, 'l2');

    $backend->get('container');

    $this->assertSame('get', $this->recorder->getLastOperation()['op']);
  }

  /**
   * Only the consistent tier has a timestamp to probe.
   *
   * The cache ID is not magic; it is the cache ID of one specific key in one
   * specific backend. A bin that happens to store that key itself is storing
   * site data and must be reported as doing so.
   *
   * @covers ::get
   *
   * @dataProvider providerNonConsistentTiers
   */
  public function testTheProbeIsRecognisedOnlyOnTheConsistentTier(string $tier): void {
    $backend = new InstrumentedBackend(new ArrayBackend(), self::BIN, $this->recorder, $tier);

    $backend->get($this->timestampCid());

    $this->assertSame('get', $this->recorder->getLastOperation()['op']);
  }

  /**
   * Provides the tiers that hold no last write timestamp of their own.
   *
   * @return array<string, array{0: string}>
   *   Test cases, each a tier name.
   */
  public static function providerNonConsistentTiers(): array {
    return [
      'the fast tier' => ['l1'],
      'the chain wrapper' => ['chain'],
      'a bin that is not chained at all' => [''],
    ];
  }

  /**
   * The probe belongs to the bin it was taken for, not to another bin's.
   *
   * @covers ::get
   */
  public function testTheProbeIsRecognisedPerBin(): void {
    $backend = new InstrumentedBackend(new ArrayBackend(), 'discovery', $this->recorder, 'l2');

    $backend->get($this->timestampCid());

    $this->assertSame('get', $this->recorder->getLastOperation()['op']);
  }

  /**
   * A backend that answers NULL missed, exactly as one that answers FALSE did.
   *
   * The redis backend returns NULL rather than FALSE for a key it does not
   * hold, so a "not FALSE" test reported a perfect hit rate on the one key that
   * is missing on precisely the requests worth looking at.
   *
   * @covers ::get
   *
   * @dataProvider providerMissingValues
   */
  public function testEveryShapeOfMissIsCountedAsMiss(mixed $answer): void {
    $inner = $this->createMock(CacheBackendInterface::class);
    $inner->method('get')->willReturn($answer);

    $backend = new InstrumentedBackend($inner, self::BIN, $this->recorder, 'l2');
    $result = $backend->get($this->timestampCid());

    $this->assertSame($answer, $result);
    $this->assertSame(0, $this->recorder->getLastOperation()['hits']);
  }

  /**
   * Provides the values a backend returns when it holds nothing.
   *
   * @return array<string, array{0: mixed}>
   *   Test cases, each a value standing for "no such entry".
   */
  public static function providerMissingValues(): array {
    return [
      'FALSE, as core does' => [FALSE],
      'NULL, as redis does' => [NULL],
    ];
  }

  /**
   * A stored entry is still a hit.
   *
   * @covers ::get
   */
  public function testStoredEntriesAreCountedAsHits(): void {
    $inner = new ArrayBackend();
    $inner->set('container', 'value');

    $backend = new InstrumentedBackend($inner, self::BIN, $this->recorder, 'l2');
    $backend->get('container');

    $this->assertSame(1, $this->recorder->getLastOperation()['hits']);
  }

  /**
   * A redirect is reported as a redirect as well as a hit.
   *
   * VariationCache stores signposts to other cache IDs in the bin it stores
   * data in. The read found something, so it is a hit, but what it found is
   * another read to make, and the report has to be able to tell the two apart.
   *
   * @covers ::get
   */
  public function testRedirectsAreReportedAlongsideTheHit(): void {
    $inner = new ArrayBackend();
    $inner->set('element', new CacheRedirect(new CacheableMetadata()));

    $backend = new InstrumentedBackend($inner, self::BIN, $this->recorder, '');
    $backend->get('element');

    $recorded = $this->recorder->getLastOperation();
    $this->assertSame(1, $recorded['hits']);
    $this->assertSame(1, $recorded['redirects']);
  }

  /**
   * The backend serving a bin is declared once, when the bin is wrapped.
   *
   * @covers ::__construct
   */
  public function testTheBackendIsRegisteredOnce(): void {
    new InstrumentedBackend(new ArrayBackend(), self::BIN, $this->recorder, 'l2');

    $this->assertSame([
      [
        'bin' => self::BIN,
        'tier' => 'l2',
        'class' => ArrayBackend::class,
        'label' => 'ArrayBackend',
        'locality' => BackendProfile::UNKNOWN,
        'estimated' => TRUE,
      ],
    ], $this->recorder->getBackends());
  }

  /**
   * One warm chained read is a probe, a fast read, and nothing else.
   *
   * This is the sequence a real request produces, driven through core's own
   * chained backend rather than through a copy of what it is believed to do,
   * so that the cache ID of the probe is pinned to core and not to this test.
   * Everything the report says about chained bins is derived from these three
   * records, and the false stale-tier alarm was born in the first of them.
   *
   * @covers ::get
   * @covers ::getMultiple
   */
  public function testWarmChainedReadProbesOnceAndReadsTheFastTier(): void {
    $consistent = new ArrayBackend();
    $fast = new ArrayBackend();

    // The state a previous request left behind: a last write timestamp old
    // enough that the fast copy counts as newer, and the entry in both tiers.
    $consistent->set($this->timestampCid(), 1000.0);
    $consistent->set('container', 'value');
    $fast->set('container', 'value');

    $chained = new ChainedFastBackend(
      new InstrumentedBackend($consistent, self::BIN, $this->recorder, 'l2'),
      new InstrumentedBackend($fast, self::BIN, $this->recorder, 'l1'),
      self::BIN,
    );
    $wrapper = new InstrumentedBackend(
      $chained,
      self::BIN,
      $this->recorder,
      'chain',
      BackendProfile::chained(ChainedFastBackend::class),
    );

    $item = $wrapper->get('container');

    $this->assertNotFalse($item);
    $this->assertSame('value', $item->data);

    $operations = $this->recorder->getOperations();
    $this->assertSame(
      [
        [InstrumentedBackend::CHAIN_PROBE, 'l2'],
        ['getMultiple', 'l1'],
        ['get', 'chain'],
      ],
      array_map(static fn (array $op): array => [$op['op'], $op['tier']], $operations),
    );

    // The consistent tier was never asked for the entry itself: the fast tier
    // answered, which is the whole purpose of chaining.
    $this->assertSame($this->timestampCid(), $operations[0]['cid']);
    $this->assertSame(1, $operations[1]['hits']);
    $this->assertSame(1, $operations[2]['hits']);
  }

  /**
   * Returns the cache ID core probes the consistent tier with.
   *
   * @return string
   *   The last write timestamp cache ID of the bin under test.
   */
  private function timestampCid(): string {
    return ChainedFastBackend::LAST_WRITE_TIMESTAMP_PREFIX . 'cache_' . self::BIN;
  }

}
