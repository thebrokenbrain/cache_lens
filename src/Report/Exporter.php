<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Report;

use Drupal\Core\Site\Settings;
use Drupal\cache_lens\Audit\ConfigurationAudit;
use Drupal\cache_lens\Storage\SampleStorageInterface;

/**
 * Packages measurements into a self-describing JSON document.
 *
 * The point of exporting is that the analysis happens somewhere else: a
 * spreadsheet, a script, a language model. Any of those has to be told what
 * the numbers mean, and none of them can read the source, so the document
 * carries its own field guide. Without it a reader has to guess what
 * "l1_stale" is, and a plausible guess is worse than no answer.
 *
 * It also carries the environment and the configuration audit alongside the
 * samples, because most of the useful conclusions come from the combination.
 * "Six hundred trips" means one thing on a site whose tag checksums are on
 * Redis and quite another when they are on the database.
 *
 * Field names, identifiers, levels and severities are always English and
 * stable, so a consumer can key on them. The prose that goes with them —
 * verdict headlines, audit titles — is translated like the rest of the
 * interface, so the document records which language it came out in rather than
 * claiming a neutrality it does not have. Anything matching on text should be
 * matching on `verdict.id` or `configuration_audit[].id` instead.
 */
final class Exporter {

  /**
   * The format version, so a consumer can tell what it is looking at.
   */
  private const FORMAT_VERSION = 1;

  /**
   * Constructs an Exporter.
   *
   * @param \Drupal\cache_lens\Storage\SampleStorageInterface $storage
   *   Where samples are kept.
   * @param \Drupal\cache_lens\Audit\ConfigurationAudit $audit
   *   The configuration audit.
   * @param \Drupal\cache_lens\Report\DiagnosisEngine $diagnosis
   *   Turns a sample into a verdict.
   * @param \Drupal\cache_lens\Report\RouteAggregator $aggregator
   *   Groups samples by page.
   */
  public function __construct(
    private readonly SampleStorageInterface $storage,
    private readonly ConfigurationAudit $audit,
    private readonly DiagnosisEngine $diagnosis,
    private readonly RouteAggregator $aggregator,
  ) {}

  /**
   * Exports every stored sample.
   *
   * @param int $limit
   *   How many samples to include, newest first.
   * @param bool $withOperations
   *   TRUE to keep the per-operation list of each sample. It is by far the
   *   largest part of a sample, so it is left out unless it was asked for.
   *
   * @return array
   *   The export document.
   */
  public function exportAll(int $limit = RouteAggregator::DEFAULT_WINDOW, bool $withOperations = FALSE): array {
    $summaries = $this->storage->listSummaries($limit);

    // Medians and baselines are computed over the same window the interface
    // uses, never over whatever --last asked for. Deriving them from the export
    // window meant that asking for five samples produced medians over those
    // five, so the same page had one median on screen and another in the file,
    // and a "typical request" figure computed from a handful of requests.
    //
    // That holds in both directions: a --last of a thousand widened the window
    // just as a --last of five narrowed it, and the fixed window is the point.
    $population = $limit === RouteAggregator::DEFAULT_WINDOW
      ? $summaries
      : $this->storage->listSummaries(RouteAggregator::DEFAULT_WINDOW);

    $samples = [];
    foreach ($summaries as $summary) {
      // Reloaded rather than taken from the summary: a stored summary has
      // already had hot_lookups and contexts stripped, and those two are among
      // the most useful things in an export. The second read is the price of
      // keeping them.
      $full = $this->storage->load((string) ($summary['id'] ?? '')) ?? $summary;

      // The per-operation list is by far the largest part of a sample and is
      // almost never what a cross-request question needs. Left out, a dozen
      // samples fit comfortably in anything that reads them; left in, the file
      // runs to megabytes and stops fitting in a language model's context.
      if (!$withOperations) {
        unset($full['operations'], $full['lookups']);
      }

      $samples[] = $this->describeSample($full, $population);
    }

    return $this->wrap($samples, $population);
  }

  /**
   * Exports one sample in full.
   *
   * @param string $id
   *   The sample identifier.
   *
   * @return array|null
   *   The export document, or NULL when the sample is gone.
   */
  public function exportOne(string $id): ?array {
    $sample = $this->storage->load($id);
    if ($sample === NULL) {
      return NULL;
    }

    $summaries = $this->storage->listSummaries(RouteAggregator::DEFAULT_WINDOW);

    return $this->wrap([$this->describeSample($sample, $summaries)], $summaries);
  }

  /**
   * Adds the verdict and the page baseline to a sample.
   *
   * @param array $sample
   *   The analysed sample.
   * @param array $summaries
   *   Every stored summary, used to work out the page baseline.
   *
   * @return array
   *   The sample with its interpretation attached.
   */
  private function describeSample(array $sample, array $summaries): array {
    $baseline = $this->aggregator->baselineFor(
      $summaries,
      (string) ($sample['route'] ?? ''),
      (string) ($sample['path'] ?? ''),
    );

    $sample['verdict'] = $this->diagnosis->diagnose($sample, $baseline)->toArray();
    $sample['page_baseline'] = $baseline;

    return $sample;
  }

  /**
   * Wraps samples with everything needed to interpret them.
   *
   * @param array $samples
   *   The described samples.
   * @param array $summaries
   *   Every stored summary.
   *
   * @return array
   *   The export document.
   */
  private function wrap(array $samples, array $summaries): array {
    return [
      'cache_lens' => [
        'format_version' => self::FORMAT_VERSION,
        'generated' => date('c'),
        'drupal_version' => \Drupal::VERSION,
        'php_version' => PHP_VERSION,
        'sample_count' => count($samples),
        // Which language the human-readable strings came out in. Field names
        // and identifiers are always English; the prose follows the interface,
        // and a consumer that does not know which is which will match on the
        // wrong thing.
        'language' => self::currentLanguage(),
      ],
      'how_to_read_this' => $this->fieldGuide(),
      'environment' => $this->environment(),
      'configuration_audit' => array_map(
        static fn ($finding): array => $finding->toArray(),
        $this->audit->run(),
      ),
      // Filtered exactly as the interface filters it, so the same page never
      // shows one median on screen and another in the file.
      'pages' => $this->aggregator->byRoute($this->aggregator->pagesOnly($summaries)),
      'samples' => $samples,
    ];
  }

  /**
   * Describes the environment the measurements were taken in.
   *
   * @return array
   *   The bins, their backends, and the module's own settings.
   */
  private function environment(): array {
    $settings = (array) Settings::get('cache_lens', []);

    return [
      'cache_bins' => $this->audit->getBinInventory(),
      'cache_tags_checksum_provider' => $this->audit->getChecksumProviderClass(),
      'sample_storage' => $this->storage->describe(),
      'cache_lens_settings' => [
        'enabled' => (bool) ($settings['enabled'] ?? FALSE),
        'sample_rate' => (int) ($settings['sample_rate'] ?? 0),
        'only_authenticated' => (bool) ($settings['only_authenticated'] ?? FALSE),
        'max_operations' => (int) ($settings['max_operations'] ?? 5000),
        'redaction' => !isset($settings['redact']) || (bool) $settings['redact'],
        'verification' => !isset($settings['verify']) || (bool) $settings['verify'],
      ],
    ];
  }

  /**
   * Names the language the document's prose came out in.
   *
   * @return string
   *   A language code, defaulting to English when Drupal cannot be asked.
   */
  private static function currentLanguage(): string {
    try {
      return \Drupal::languageManager()->getCurrentLanguage()->getId();
    }
    catch (\Throwable) {
      return 'en';
    }
  }

  /**
   * Explains every field a consumer is likely to misread.
   *
   * Only the ones where a wrong guess leads to a wrong conclusion. Obvious
   * fields are left out so the ones that matter are not buried.
   *
   * @return array
   *   The field guide.
   */
  private function fieldGuide(): array {
    return [
      'what_this_is' => 'Measurements of Drupal cache activity, one entry per sampled HTTP request, taken by the Cache Lens module.',
      'about_the_language' => 'Field names, identifiers, levels and severities are English and stable, and are what to key on. Human-readable prose — verdict.headline, verdict.detail, configuration_audit[].title and .summary — is translated like the rest of the interface and comes out in the language named by cache_lens.language. Match on verdict.id and configuration_audit[].id, never on their text.',
      'the_central_idea' => 'A round trip is one time the PHP process had to leave and ask a cache server for something. It is what a remote cache bills for, and on a deployment where the cache is in another availability zone it is what the page waits for. Reads answered from memory inside the process are not round trips: they never leave. They still take a little time, which is reported separately as local_ms. Counting cache operations instead would be misleading: one getMultiple of 40 keys is a single round trip against a backend that pipelines, 42 against the phpredis backend, which wraps the same reads in a transaction rather than a pipeline, and none against APCu.',
      'how_round_trips_are_derived' => 'They are worked out from the operation and the backend using a table of verified per-backend behaviour, not measured directly. The table records what each contrib backend really does, which is not always what its code reads like: the redis module groups commands with the client multi() call, and in phpredis that opens a transaction whose every queued command is its own round trip, while in Predis it is a genuine pipeline that costs one. Where a backend is not recognised the count is a pessimistic guess and the bin is flagged estimated=true. The verification block, when present, carries what the cache server itself reported, which is the only figure that was not derived.',
      'known_blind_spots' => [
        'The bootstrap container cache is built before the service container exists and is never measured. On a site that stores it in Redis this is real traffic missing from every figure.',
        'Requests answered by the internal page cache never reach Drupal and leave no sample at all, so an export is not a picture of all traffic.',
        'Cache bins registered directly with a cache.bin tag, bypassing cache_factory, are not measured.',
        'The redis module can also move the lock and flood services onto Redis, and its example.services.yml does. Those are not cache bins, so their commands never reach this module: they are real traffic to the same server that no sample can show, and they are the usual explanation for a verification gap on a page that submits a form or acquires a lock.',
      ],
      'fields' => [
        'wall_ms' => 'Milliseconds from the start of the request to the end of kernel termination. It includes work done after the response was sent, so it is not what a browser measures.',
        'cache_ms' => 'Milliseconds spent inside cache backend calls. network_ms plus local_ms.',
        'network_ms' => 'Of cache_ms, the part spent waiting on a cache server or the database.',
        'local_ms' => 'Of cache_ms, the part spent reading caches inside this PHP process.',
        'cpu_ms' => 'CPU consumed between the first cache bin being wrapped and the end of the request. It is a floor, not the whole request.',
        'unaccounted_ms' => 'wall_ms minus cache_ms: everything that was not the cache, which on most pages is building and rendering.',
        'totals.round_trips' => 'Times the process left to reach a cache. Equals totals.remote plus totals.db.',
        'totals.remote' => 'Round trips to a cache server such as Redis or Memcache.',
        'totals.db' => 'Round trips to the site database, when a bin is stored there.',
        'totals.local' => 'A count of OPERATIONS answered inside the process. These are not round trips and contribute zero to totals.round_trips.',
        'totals.reads' => 'Cache entries the page asked for. On a two-tier bin this is what the caller asked for, not the sum of what the tiers saw.',
        'totals.hits' => 'Cache entries that came back.',
        'totals.redirects' => 'Reads that returned a pointer to another cache entry rather than data. Following one is another sequential round trip that cannot start until the first answers.',
        'totals.hit_rate' => 'Percentage of data reads that found data. Redirects are excluded from both sides of the fraction.',
        'totals.writes' => 'Cache entries the page stored. A high value with a low hit rate usually means the cache was cold, not that something is wrong.',
        'totals.l1_hits' => 'Entries the in-process tier of a two-tier bin still held. Not all of them were used: compare with l1_stale, which counts the ones that were then discarded as too old to trust.',
        'totals.l2_hits' => 'Entries fetched from the shared cache of a two-tier bin.',
        'totals.l1_stale' => 'Entries that WERE in the in-process tier but were discarded as older than the last write to that bin, and fetched again over the network. A high value means the near copy is warm and useless, which happens when something writes to the bin on a normal page load.',
        'totals.probes' => 'Reads of the last-write timestamp that a two-tier bin performs once per bin per request. They are real round trips but are not reads of site data, so they are excluded from reads, hits and writes.',
        'totals.stamps' => 'Writes of that same last-write timestamp, which a two-tier bin performs after every write to the bin. Counted separately from probes because they cost the same but mean the opposite: a stamp is what invalidates every container\'s in-process copy.',
        'totals.estimated' => 'True when at least one backend was not recognised and its round trips are a pessimistic guess.',
        'totals.lookups' => 'Logical render cache lookups. One lookup can cost several round trips when it has to follow pointers.',
        'totals.amplification' => 'Read round trips divided by the lookups that reached a backend, so it is an average over those and not a per-fragment figure. Two is the ordinary cost of a fragment that varies by something: one pointer followed, then the read. The module raises its "amplified" verdict from 3, which is the figure to compare against rather than any rule of thumb.',
        'bins[].bin' => 'The cache bin name. Drupal splits its cache into named areas: render holds page fragments, config holds settings, discovery holds what Drupal knows about itself.',
        'bins[].chained' => 'True when the bin keeps an in-process copy in front of a shared cache.',
        'bins[].ops' => 'Backend calls. A two-tier bin records one per tier, so this exceeds the number of things the page asked for.',
        'verification.counted' => 'Of totals.round_trips, the ones that went to the cache server this block compares against. It excludes trips to the database and is therefore smaller than totals.round_trips on any site that caches in both.',
        'verification.unexplained' => 'Commands the server executed that the counted trips do not account for. Zero is the goal. A large value means either traffic that was never measured, such as the cache read during start-up, or a backend behaving differently from the verified table.',
        'verification.bytes_out' => 'Bytes the cache server sent to this request, and bytes_in what it received. This is the half of the cost round trips cannot see: turning on payload compression leaves the trip count identical and moves these by a large factor. Same isolation caveat as the command count.',
        'verification.commands' => 'Commands the cache server reported executing during the request. Not quite the same unit as round trips, because a genuinely pipelined read is several commands in one trip, so this sits a little above round_trips. A large gap is worth investigating rather than explaining away: it means traffic that was never measured.',
        'verification.isolated' => 'False means other clients were connected to the cache server, so the command count includes traffic that was not this request. Treat it as an upper bound.',
        'verdict' => 'The module\'s own reading of the sample, with the rule that fired. Levels: attention, watch, context, unreliable, healthy.',
        'page_baseline' => 'Median figures across every sample of the same page, or null below three samples. A single request is dominated by noise; compare against this rather than against another single request.',
        'pages[]' => 'Every page with at least one sample, with medians. This is the right place to judge whether a change helped.',
      ],
      'suggested_questions' => [
        'Which bins account for most of totals.remote, and is that proportion the same on every sample of the page?',
        'Is cache_ms a large share of wall_ms, or is the page slow for reasons that have nothing to do with the cache?',
        'Does l1_stale stay high across samples? If so, something writes to a two-tier bin on a normal page load.',
        'Do the configuration_audit findings explain any of the numbers, particularly cache tag validation going to the database while bins are remote?',
        'Compare the cold sample of a page against its warm ones: the difference is what the site pays to fill its cache.',
      ],
    ];
  }

}
