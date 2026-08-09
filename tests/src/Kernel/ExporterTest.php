<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Kernel;

use Drupal\cache_lens\Cache\BackendProfile;
use Drupal\cache_lens\Recorder\Recorder;
use Drupal\cache_lens\Report\Exporter;
use Drupal\cache_lens\Storage\SampleStorageInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the document handed to whatever analyses the measurements elsewhere.
 *
 * The export exists so that the analysis can happen somewhere the module has no
 * say in: a script, a spreadsheet, a language model. None of those can read the
 * source, so the two properties worth defending are that the document carries
 * everything needed to interpret it, and that its field guide describes fields
 * that genuinely exist. A guide that has drifted from the samples is worse than
 * no guide, because a reader who is told what "l1_stale" means will believe it.
 *
 * The samples are therefore built by the real analyser rather than written out
 * by hand: if the stored shape ever changes without the field guide changing
 * with it, that is exactly the failure this test has to catch, and a hand
 * written fixture would happily agree with a guide that no longer matches
 * anything.
 *
 * @group cache_lens
 */
#[RunTestsInSeparateProcesses]
final class ExporterTest extends CacheLensKernelTestBase {

  /**
   * The exporter under test.
   */
  private Exporter $exporter;

  /**
   * Where the samples under test are kept.
   *
   * The base class points this service at the in-memory double, so nothing
   * written here can survive the test.
   */
  private SampleStorageInterface $storage;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->exporter = $this->container->get('cache_lens.exporter');
    $this->storage = $this->container->get('cache_lens.storage');
  }

  /**
   * The document carries the measurements and everything needed to read them.
   */
  public function testTheDocumentIsSelfContained(): void {
    $this->store('one');

    $document = $this->exporter->exportAll();

    $this->assertSame(
      [
        'cache_lens',
        'how_to_read_this',
        'environment',
        'configuration_audit',
        'pages',
        'samples',
      ],
      array_keys($document),
    );

    // The header is what tells a consumer whether it understands the rest.
    $this->assertSame(1, $document['cache_lens']['format_version']);
    $this->assertSame(1, $document['cache_lens']['sample_count']);

    // Numbers mean different things on different cache stacks, so the stack is
    // part of the document rather than something the reader has to be told.
    $this->assertArrayHasKey('cache_bins', $document['environment']);
    $this->assertArrayHasKey('cache_lens_settings', $document['environment']);
  }

  /**
   * A request that is no longer stored has nothing to export.
   */
  public function testAnUnknownRequestExportsNothing(): void {
    $this->store('one');

    $this->assertNull($this->exporter->exportOne('never-recorded'));
  }

  /**
   * One request exports on its own, with the same wrapper as the whole set.
   */
  public function testOneRequestExportsWithItsOwnInterpretation(): void {
    $this->store('one');
    $this->store('two');

    $document = $this->exporter->exportOne('two');

    $this->assertNotNull($document);
    $this->assertCount(1, $document['samples']);
    $this->assertSame('two', $document['samples'][0]['id']);
    $this->assertArrayHasKey('how_to_read_this', $document);
    $this->assertArrayHasKey('configuration_audit', $document);
  }

  /**
   * The summary drops the per-call detail; asking for it keeps it.
   *
   * This is the difference between a file a language model can read and one it
   * cannot: the per-operation list is the bulk of a sample and almost never
   * what a cross-request question needs.
   */
  public function testThePerCallDetailIsOptional(): void {
    $this->store('one');

    $summary = $this->exporter->exportAll()['samples'][0];
    $full = $this->exporter->exportAll(200, TRUE)['samples'][0];

    $this->assertArrayNotHasKey('operations', $summary);
    $this->assertArrayNotHasKey('lookups', $summary);

    $this->assertNotEmpty($full['operations']);
    $this->assertNotEmpty($full['lookups']);

    // Everything else survives the summarising, or the two files would not be
    // answering the same questions.
    $this->assertSame($full['totals'], $summary['totals']);
    $this->assertSame($full['bins'], $summary['bins']);
  }

  /**
   * Every sample carries the module's own reading and its page's baseline.
   */
  public function testEverySampleCarriesItsVerdictAndBaseline(): void {
    $this->store('one');
    $this->store('two');

    foreach ($this->exporter->exportAll()['samples'] as $sample) {
      $this->assertArrayHasKey('verdict', $sample);
      $this->assertArrayHasKey('level', $sample['verdict']);

      // The key is always there even when there is no baseline yet, so a
      // consumer can tell "not enough history" from "field not exported".
      $this->assertArrayHasKey('page_baseline', $sample);
    }
  }

  /**
   * Below three samples of a page there is no baseline to compare against.
   *
   * A single request is dominated by noise, so exporting a median of one would
   * invite exactly the wrong conclusion.
   */
  public function testThereIsNoPageBaselineUntilThereIsHistory(): void {
    $this->store('one', '/node/1', 'entity.node.canonical');
    $this->store('two', '/node/1', 'entity.node.canonical');

    foreach ($this->exporter->exportAll()['samples'] as $sample) {
      $this->assertNull($sample['page_baseline']);
    }

    $this->store('three', '/node/1', 'entity.node.canonical');

    foreach ($this->exporter->exportAll()['samples'] as $sample) {
      $this->assertNotNull($sample['page_baseline']);
      $this->assertSame(3, $sample['page_baseline']['samples']);
    }
  }

  /**
   * A sample of another page does not count towards this page's baseline.
   */
  public function testTheBaselineOnlyCountsSamplesOfTheSamePage(): void {
    $this->store('one', '/node/1', 'entity.node.canonical');
    $this->store('two', '/node/1', 'entity.node.canonical');
    $this->store('three', '/user/1', 'entity.user.canonical');

    $baselines = [];
    foreach ($this->exporter->exportAll()['samples'] as $sample) {
      $baselines[$sample['id']] = $sample['page_baseline'];
    }

    $this->assertNull($baselines['one']);
    $this->assertNull($baselines['two']);
    $this->assertNull($baselines['three']);
  }

  /**
   * The field guide describes fields the samples actually carry.
   */
  public function testTheFieldGuideDescribesFieldsThatExist(): void {
    $this->store('one');

    $document = $this->exporter->exportAll();
    $guide = $document['how_to_read_this'];
    $sample = $document['samples'][0];

    $this->assertNotEmpty($guide['fields']);
    $this->assertNotEmpty($guide['known_blind_spots']);
    $this->assertNotEmpty($guide['suggested_questions']);

    // Named explicitly because these are the three a wrong guess ruins: the
    // headline figure, the counter whose name says nothing, and the only block
    // in the document that was measured rather than derived.
    $this->assertArrayHasKey('totals.round_trips', $guide['fields']);
    $this->assertArrayHasKey('totals.l1_stale', $guide['fields']);
    $this->assertArrayHasKey('verification.isolated', $guide['fields']);

    $this->assertArrayHasKey('round_trips', $sample['totals']);
    $this->assertArrayHasKey('l1_stale', $sample['totals']);
    $this->assertArrayHasKey('isolated', $sample['verification']);

    // And then the whole guide, so a field renamed in the analyser cannot go on
    // being explained under its old name.
    foreach (array_keys($guide['fields']) as $field) {
      $this->assertTrue(
        $this->fieldExists((string) $field, $document, $sample),
        sprintf('The field guide explains "%s", which no exported document carries.', $field),
      );
    }
  }

  /**
   * Says whether a field named by the guide resolves to somewhere real.
   *
   * @param string $field
   *   The name used in the guide.
   * @param array $document
   *   The export document.
   * @param array $sample
   *   One described sample from that document.
   *
   * @return bool
   *   TRUE when the name addresses something the document carries.
   */
  private function fieldExists(string $field, array $document, array $sample): bool {
    // The guide names three shapes: a list on the document itself ("pages[]"),
    // a path inside one entry of a list on a sample ("bins[].bin"), and a plain
    // path into a sample ("totals.round_trips").
    if (str_ends_with($field, '[]')) {
      return array_key_exists(substr($field, 0, -2), $document);
    }

    if (str_contains($field, '[].')) {
      [$list, $path] = explode('[].', $field, 2);
      $entries = $sample[$list] ?? [];
      $first = is_array($entries) ? reset($entries) : FALSE;

      return is_array($first) && $this->pathExists($first, $path);
    }

    return $this->pathExists($sample, $field);
  }

  /**
   * Walks a dotted path through nested arrays.
   *
   * @param array $data
   *   The array to walk.
   * @param string $path
   *   The dotted path.
   *
   * @return bool
   *   TRUE when every step exists. A step holding NULL still counts, because
   *   "measured and empty" is a value the export deliberately publishes.
   */
  private function pathExists(array $data, string $path): bool {
    $cursor = $data;

    foreach (explode('.', $path) as $step) {
      if (!is_array($cursor) || !array_key_exists($step, $cursor)) {
        return FALSE;
      }
      $cursor = $cursor[$step];
    }

    return TRUE;
  }

  /**
   * Analyses and stores one sample, as a measured request would.
   *
   * @param string $id
   *   The sample identifier.
   * @param string $path
   *   The request path.
   * @param string $route
   *   The route name.
   */
  private function store(string $id, string $path = '/', string $route = '<front>'): void {
    $analyzer = $this->container->get('cache_lens.analyzer');

    $this->storage->save($analyzer->analyze(
      [
        'ops' => [
          // A plain remote bin: one thing read, one thing written back.
          $this->op(bin: 'render', locality: BackendProfile::REMOTE, lookup: 0),
          $this->op(bin: 'render', op: 'set', locality: BackendProfile::REMOTE, hits: 0, lookup: 0),
          // A two-tier bin, recorded the way the wrapper records one: once for
          // the chain the caller talked to and once for each tier behind it.
          // Three of the four entries the chain returned, two of them from the
          // shared tier, which leaves one of the fast tier's two hits stale.
          $this->op(bin: 'config', tier: 'chain', locality: BackendProfile::CHAIN, requested: 4, hits: 3, roundTrips: 0),
          $this->op(bin: 'config', tier: 'l1', locality: BackendProfile::LOCAL, requested: 4, hits: 2, roundTrips: 0),
          $this->op(bin: 'config', tier: 'l2', locality: BackendProfile::REMOTE, requested: 2, hits: 2),
        ],
        'lookups' => [
          [
            Recorder::LOOKUP_BIN => 'render',
            Recorder::LOOKUP_KEYS => 'block:system_branding_block',
            Recorder::LOOKUP_CONTEXTS => ['languages:language_interface'],
            Recorder::LOOKUP_OP => 'get',
            Recorder::LOOKUP_HIT => TRUE,
            Recorder::LOOKUP_DURATION => 1000,
          ],
        ],
        'backends' => [
          $this->backend('render', '', 'Redis\\Cache\\PhpRedis', 'Redis', BackendProfile::REMOTE),
          $this->backend('config', 'l1', 'Drupal\\Core\\Cache\\ApcuBackend', 'APCu', BackendProfile::LOCAL),
          $this->backend('config', 'l2', 'Redis\\Cache\\PhpRedis', 'Redis', BackendProfile::REMOTE),
        ],
        'checksums' => [
          'count' => 4,
          'tags' => 9,
          'queries' => 4,
          'duration' => 250000,
        ],
        // Present so the guide's verification entries have something to
        // describe: it is the only block in the document that was reported by
        // the cache server rather than derived by the module.
        'verification' => [
          'server' => 'Redis',
          'commands' => 7,
          'by_command' => ['get' => 4, 'set' => 3],
          'isolated' => TRUE,
          'clients' => 1,
        ],
      ],
      [
        'id' => $id,
        'time' => 1700000000.0,
        'path' => $path,
        'route' => $route,
        'method' => 'GET',
        'status' => 200,
        'uid' => 0,
        'authenticated' => FALSE,
        'core_version' => \Drupal::VERSION,
        'core_major' => 10,
        'wall_ms' => 120.0,
        'cpu_ms' => 40.0,
        'checksum_provider' => 'Drupal\\Core\\Cache\\DatabaseCacheTagsChecksum',
      ],
    ));
  }

  /**
   * Builds one recorded operation in the recorder's positional layout.
   *
   * @param string $bin
   *   The cache bin name.
   * @param string $op
   *   The backend method that was called.
   * @param string $tier
   *   The chained tier: "l1", "l2", "chain" or an empty string.
   * @param string $locality
   *   One of the locality constants.
   * @param int $requested
   *   How many cache entries the call asked for.
   * @param int $hits
   *   How many came back.
   * @param int $roundTrips
   *   How many times the call left the process.
   * @param int $lookup
   *   The index of the logical lookup this belongs to, or -1 for none.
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
    int $lookup = -1,
  ): array {
    return [
      Recorder::OP_BIN => $bin,
      Recorder::OP_NAME => $op,
      Recorder::OP_TIER => $tier,
      Recorder::OP_LOCALITY => $locality,
      Recorder::OP_REQUESTED => $requested,
      Recorder::OP_HITS => $hits,
      Recorder::OP_ROUND_TRIPS => $roundTrips,
      Recorder::OP_DURATION => 120000,
      Recorder::OP_CID => $bin . ':cid',
      Recorder::OP_LOOKUP => $lookup,
      Recorder::OP_REDIRECTS => 0,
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
   *
   * @return array
   *   The backend description.
   */
  private function backend(
    string $bin,
    string $tier,
    string $class,
    string $label,
    string $locality,
  ): array {
    return [
      'bin' => $bin,
      'tier' => $tier,
      'class' => $class,
      'label' => $label,
      'locality' => $locality,
      'estimated' => FALSE,
    ];
  }

}
