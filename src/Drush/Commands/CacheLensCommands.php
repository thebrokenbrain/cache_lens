<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Drush\Commands;

use Consolidation\AnnotatedCommand\CommandResult;
use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\cache_lens\Audit\AuditFinding;
use Drupal\cache_lens\Audit\ConfigurationAudit;
use Drupal\cache_lens\Report\Exporter;
use Drupal\cache_lens\Storage\SampleStorageFactory;
use Drupal\cache_lens\Storage\SampleStorageInterface;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Runs the audit and reads back stored samples from the command line.
 *
 * The audit is the half of this module worth automating. It needs no sampled
 * traffic, its findings are deterministic and several of them are one line in
 * settings.php, so a pipeline can run it against a built site and refuse to
 * promote a release that would spend its request budget in the wrong place.
 * That is why the audit carries an exit code and the reporting commands do not.
 *
 * Nothing here writes to standard output except the formatted result, so
 * --format=json stays parseable and the commands compose with jq.
 *
 * Drush discovers this class from its location under src/Drush/Commands and
 * builds it through AutowireTrait, which is why the module declares no Drush
 * service of its own.
 */
final class CacheLensCommands extends DrushCommands {

  use AutowireTrait;

  /**
   * The name of the configuration audit command.
   */
  public const AUDIT = 'cache-lens:audit';

  /**
   * The name of the sample listing command.
   */
  public const REPORT = 'cache-lens:report';

  /**
   * The name of the sample discarding command.
   */
  public const CLEAR = 'cache-lens:clear';

  /**
   * The name of the JSON export command.
   */
  public const EXPORT = 'cache-lens:export';

  /**
   * How many samples the export includes when nothing else is asked for.
   *
   * The same figure the download link on the report uses, so the file a
   * pipeline produces and the file a person downloads describe the same window.
   */
  private const EXPORT_DEFAULT_LIMIT = 200;

  /**
   * Constructs a CacheLensCommands.
   *
   * @param \Drupal\cache_lens\Audit\ConfigurationAudit $audit
   *   The configuration audit.
   * @param \Drupal\cache_lens\Storage\SampleStorageInterface $storage
   *   Where samples are kept.
   * @param \Drupal\cache_lens\Report\Exporter $exporter
   *   Builds the self-describing export document.
   */
  public function __construct(
    #[Autowire(service: 'cache_lens.audit')]
    private readonly ConfigurationAudit $audit,
    #[Autowire(service: 'cache_lens.storage')]
    private readonly SampleStorageInterface $storage,
    #[Autowire(service: 'cache_lens.exporter')]
    private readonly Exporter $exporter,
  ) {
    parent::__construct();
  }

  /**
   * Audit how the site's cache is wired.
   *
   * @param array $options
   *   The command options.
   *
   * @return \Consolidation\AnnotatedCommand\CommandResult
   *   The findings, most severe first, with a failing exit code when any of
   *   them is critical.
   */
  #[CLI\Command(name: self::AUDIT, aliases: ['cache-lens-audit'])]
  #[CLI\FieldLabels(labels: [
    'severity' => 'Severity',
    'title' => 'Finding',
    'evidence' => 'Evidence',
    'remedy' => 'Remedy',
    'summary' => 'Summary',
    'id' => 'ID',
  ])]
  #[CLI\DefaultTableFields(fields: ['severity', 'title', 'evidence', 'remedy'])]
  #[CLI\FilterDefaultField(field: 'severity')]
  #[CLI\Usage(name: 'drush cache-lens:audit', description: 'Show every finding as a table.')]
  #[CLI\Usage(name: 'drush cache-lens:audit --format=json', description: 'Emit the findings as JSON, including the full summary of each one.')]
  #[CLI\Usage(name: 'drush cache-lens:audit --filter="severity=critical"', description: 'Show only the findings that cost round trips.')]
  public function audit(array $options = ['format' => 'table']): CommandResult {
    $rows = [];
    $critical = FALSE;

    foreach ($this->audit->run() as $finding) {
      $rows[$finding->id] = $finding->toArray();
      $critical = $critical || $finding->severity === AuditFinding::CRITICAL;
    }

    // A critical finding names a misconfiguration that is costing round trips
    // on every request, so it is worth failing a build over.
    return CommandResult::dataWithExitCode(
      new RowsOfFields($rows),
      $critical ? self::EXIT_FAILURE : self::EXIT_SUCCESS,
    );
  }

  /**
   * List the requests Cache Lens has sampled.
   *
   * @param array $options
   *   The command options.
   *
   * @return \Consolidation\OutputFormatters\StructuredData\RowsOfFields
   *   One row per sample, newest first.
   *
   * @throws \RuntimeException
   *   When the configured sample storage cannot be used in this environment.
   */
  #[CLI\Command(name: self::REPORT, aliases: ['cache-lens-report'])]
  #[CLI\Option(name: 'last', description: 'How many of the newest samples to list.')]
  #[CLI\FieldLabels(labels: [
    'id' => 'Sample',
    'time' => 'Time',
    'method' => 'Method',
    'status' => 'Status',
    'path' => 'Path',
    'route' => 'Route',
    'round_trips' => 'Round trips',
    'remote' => 'Remote',
    'db' => 'Database',
    'local' => 'Local',
    'reads' => 'Reads',
    'writes' => 'Writes',
    'hit_rate' => 'Hit rate %',
    'lookups' => 'Lookups',
    'amplification' => 'Amplification',
    'checksums' => 'Tag checks',
    'cache_ms' => 'Cache ms',
    'wall_ms' => 'Wall ms',
  ])]
  #[CLI\DefaultTableFields(fields: [
    'id',
    'time',
    'path',
    'round_trips',
    'remote',
    'db',
    'cache_ms',
    'wall_ms',
  ])]
  #[CLI\FilterDefaultField(field: 'path')]
  #[CLI\Usage(name: 'drush cache-lens:report', description: 'List the twenty newest samples.')]
  #[CLI\Usage(name: 'drush cache-lens:report --last=5 --format=json', description: 'Emit the five newest samples as JSON.')]
  #[CLI\Usage(name: 'drush cache-lens:report --filter="path*=/node"', description: 'List only the samples taken on node paths.')]
  public function report(array $options = ['format' => 'table', 'last' => 20]): RowsOfFields {
    if (!$this->storage->isAvailable()) {
      throw new \RuntimeException(sprintf(
        'Cache Lens cannot read its samples: %s is unavailable in this environment.',
        $this->storage->describe(),
      ));
    }

    $limit = max(1, (int) $options['last']);

    $rows = [];
    foreach ($this->storage->listSummaries($limit) as $summary) {
      $row = $this->summariseSample($summary);
      $rows[$row['id']] = $row;
    }

    return new RowsOfFields($rows);
  }

  /**
   * Discard every sample Cache Lens has stored.
   */
  #[CLI\Command(name: self::CLEAR, aliases: ['cache-lens-clear'])]
  #[CLI\Usage(name: 'drush cache-lens:clear', description: 'Throw away the stored samples and start measuring from a clean slate.')]
  public function clear(): void {
    // Every storage this site could be using, not only the one this process
    // selected. A Drush run without apc.enable_cli falls back to files while
    // the web server keeps its samples in APCu, so clearing "the" storage used
    // to report success and leave the samples the operator meant untouched.
    $cleared = [];
    foreach (SampleStorageFactory::createAll() as $storage) {
      if (!$storage->isAvailable()) {
        continue;
      }
      $storage->clear();
      $cleared[] = $storage->describe();
    }

    if ($cleared === []) {
      $this->io()->warning(sprintf(
        'No sample storage was reachable from this process, so nothing was discarded. This process would have used %s.',
        $this->storage->describe(),
      ));
      return;
    }

    $this->io()->success(sprintf('Discarded the samples held in %s.', implode(' and ', $cleared)));

    // APCu is per process, so even a successful clear here cannot reach the
    // samples of a web container this command never runs in.
    if (\function_exists('apcu_enabled') && !apcu_enabled()) {
      $this->io()->note('APCu is not enabled for the command line, so samples held in the APCu of a web process were not reachable from here. Use file storage on a shared path when both have to be cleared together.');
    }
  }

  /**
   * Export the measurements as a self-describing JSON document.
   *
   * The point of this command is to hand the measurements to something else: a
   * script, a spreadsheet, a language model. The document therefore carries the
   * environment, the configuration audit and an explanation of every field it
   * is possible to misread, so whatever reads it never has to guess.
   *
   * It deliberately does not use Drush's own --format machinery. The other
   * commands emit rows and let the formatter decide how to print them; this one
   * emits a single document whose shape is the whole point, and flattening it
   * into rows would destroy exactly what makes it readable.
   *
   * @param array $options
   *   The command options.
   *
   * @throws \RuntimeException
   *   When the configured sample storage cannot be used in this environment, or
   *   when the document could not be written to the requested path.
   * @throws \JsonException
   *   When the document cannot be encoded, which would otherwise be handed on
   *   as an empty file.
   */
  #[CLI\Command(name: self::EXPORT, aliases: ['cache-lens-export'])]
  #[CLI\Option(name: 'last', description: 'How many of the newest samples to include.')]
  #[CLI\Option(name: 'full', description: 'Include the per-operation list of every sample. Far larger: on a real site fourteen samples came to 319 KB summarised and 4.9 MB in full.')]
  #[CLI\Option(name: 'file', description: 'Write the document to this path instead of standard output.')]
  #[CLI\Usage(name: 'drush cache-lens:export', description: 'Print the document, ready to pipe into jq or into a file.')]
  #[CLI\Usage(name: 'drush cache-lens:export --last=20 --file=cache-lens.json', description: 'Write the twenty newest samples to a file.')]
  #[CLI\Usage(name: 'drush cache-lens:export --full --file=cache-lens-full.json', description: 'Write everything, including the per-call list kept in each sample.')]
  public function export(
    array $options = ['last' => self::EXPORT_DEFAULT_LIMIT, 'full' => FALSE, 'file' => self::REQ],
  ): void {
    if (!$this->storage->isAvailable()) {
      throw new \RuntimeException(sprintf(
        'Cache Lens cannot read its samples: %s is unavailable in this environment.',
        $this->storage->describe(),
      ));
    }

    $document = $this->exporter->exportAll(
      max(1, (int) $options['last']),
      (bool) $options['full'],
    );

    // Pretty printed for the same reason the download is: these documents are
    // read and skimmed far more often than they are stored, and a reader who
    // can see the shape before handing it on is a reader who notices when the
    // wrong window was exported. Slashes and Unicode are left alone so paths
    // and translated strings survive a human reading of the file.
    $json = json_encode(
      $document,
      JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
    );

    // An option declared with REQ and left unset arrives as NULL rather than as
    // a string, so the presence of a path is what decides, not its emptiness.
    $path = is_string($options['file'] ?? NULL) ? trim($options['file']) : '';
    if ($path === '') {
      // Straight to standard output and nothing else, so the command composes:
      // any progress message here would end up inside the piped document.
      $this->output()->writeln($json);
      return;
    }

    if (@file_put_contents($path, $json) === FALSE) {
      throw new \RuntimeException(sprintf('Could not write the export to %s.', $path));
    }

    // The file holds cache IDs and request paths, which the module treats as
    // sensitive everywhere else it writes them. Left to the default umask it
    // landed world readable, so a pipeline writing an export into a shared
    // directory published it to every account on the host.
    @chmod($path, 0600);

    $this->io()->success(sprintf(
      'Wrote %d sample(s) to %s.',
      count($document['samples'] ?? []),
      $path,
    ));
  }

  /**
   * Flattens one stored sample into a single table row.
   *
   * The stored shape nests the counters under totals and checksums, which reads
   * well in the interface but cannot be a table, and would make --fields on
   * this command address nothing.
   *
   * @param array $summary
   *   One sample summary, as returned by the storage.
   *
   * @return array
   *   The row, keyed by field name.
   */
  private function summariseSample(array $summary): array {
    $totals = (array) ($summary['totals'] ?? []);
    $checksums = (array) ($summary['checksums'] ?? []);

    return [
      'id' => (string) ($summary['id'] ?? ''),
      'time' => date('Y-m-d H:i:s', (int) ($summary['time'] ?? 0)),
      'method' => (string) ($summary['method'] ?? ''),
      'status' => (int) ($summary['status'] ?? 0),
      'path' => (string) ($summary['path'] ?? ''),
      'route' => (string) ($summary['route'] ?? ''),
      'round_trips' => (int) ($totals['round_trips'] ?? 0),
      'remote' => (int) ($totals['remote'] ?? 0),
      'db' => (int) ($totals['db'] ?? 0),
      'local' => (int) ($totals['local'] ?? 0),
      'reads' => (int) ($totals['reads'] ?? 0),
      'writes' => (int) ($totals['writes'] ?? 0),
      'hit_rate' => isset($totals['hit_rate']) ? (int) $totals['hit_rate'] : NULL,
      'lookups' => (int) ($totals['lookups'] ?? 0),
      'amplification' => isset($totals['amplification']) ? (float) $totals['amplification'] : NULL,
      'checksums' => (int) ($checksums['count'] ?? 0),
      'cache_ms' => (float) ($summary['cache_ms'] ?? 0),
      'wall_ms' => (float) ($summary['wall_ms'] ?? 0),
    ];
  }

}
