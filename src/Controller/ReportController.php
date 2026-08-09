<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Link;
use Drupal\Core\Site\Settings;
use Drupal\Core\Url;
use Drupal\cache_lens\Audit\AuditFinding;
use Drupal\cache_lens\Audit\ConfigurationAudit;
use Drupal\cache_lens\Cache\InstrumentedBackend;
use Drupal\cache_lens\Report\Diagnosis;
use Drupal\cache_lens\Report\DiagnosisEngine;
use Drupal\cache_lens\Report\Localised;
use Drupal\cache_lens\Report\RouteAggregator;
use Drupal\cache_lens\Storage\SampleStorageInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Renders the sample list, the request detail, the route view and the audit.
 *
 * The detail page is built in three tiers. What a first-time reader needs is a
 * verdict and three numbers; what an experienced reader needs is everything.
 * Putting the second in front of the first is what made the earlier version
 * unreadable to the audience it was written for.
 */
final class ReportController extends ControllerBase {

  /**
   * Constructs a ReportController.
   *
   * @param \Drupal\cache_lens\Storage\SampleStorageInterface $storage
   *   Where samples are kept.
   * @param \Drupal\cache_lens\Audit\ConfigurationAudit $configurationAudit
   *   The configuration audit.
   * @param \Drupal\cache_lens\Report\DiagnosisEngine $diagnosis
   *   Turns a sample into a verdict.
   * @param \Drupal\cache_lens\Report\RouteAggregator $aggregator
   *   Groups samples so nothing is concluded from a single request.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $dateFormatter
   *   The date formatter.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack, used to read the filter query parameters.
   */
  public function __construct(
    private readonly SampleStorageInterface $storage,
    private readonly ConfigurationAudit $configurationAudit,
    private readonly DiagnosisEngine $diagnosis,
    private readonly RouteAggregator $aggregator,
    private readonly DateFormatterInterface $dateFormatter,
    private readonly RequestStack $requestStack,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('cache_lens.storage'),
      $container->get('cache_lens.audit'),
      $container->get('cache_lens.diagnosis'),
      $container->get('cache_lens.route_aggregator'),
      $container->get('date.formatter'),
      $container->get('request_stack'),
    );
  }

  /**
   * Lists the most recent samples.
   *
   * @return array
   *   A render array.
   */
  public function overview(): array {
    $build = ['#attached' => ['library' => ['cache_lens/report']]];

    $stored = $this->storage->listSummaries(RouteAggregator::DEFAULT_WINDOW);

    if ($stored === []) {
      $build['empty'] = $this->buildEmptyState();
      return $build;
    }

    $build['banner'] = $this->buildStatusBanner();
    $build['medians'] = $this->buildMedianStrip($this->aggregator->overall($this->aggregator->pagesOnly($stored)));
    $build['filter'] = $this->formBuilder()->getForm('\Drupal\cache_lens\Form\SampleFilterForm');

    $samples = $this->filterSamples($stored);
    if ($samples === []) {
      $build['none'] = [
        '#theme' => 'status_messages',
        '#message_list' => ['status' => [$this->t('No sample matches that filter.')]],
      ];
      return $build;
    }

    $rows = [];
    foreach ($samples as $summary) {
      $totals = $summary['totals'] ?? [];
      $verdict = $this->diagnosis->diagnose($summary);
      $wall = (float) ($summary['wall_ms'] ?? 0);
      $cache = (float) ($summary['cache_ms'] ?? 0);

      $rows[] = [
        'data' => [
          ['data' => $this->buildChip($verdict), 'class' => ['cache-lens-cell-status']],
          $this->dateFormatter->format((int) ($summary['time'] ?? 0), 'custom', 'H:i:s'),
          ['data' => $this->buildPageCell($summary), 'class' => ['cache-lens-cell-page']],
          $summary['authenticated'] ? $this->t('signed in') : $this->t('visitor'),
          [
            'data' => $this->buildStacked(
              Localised::milliseconds($cache),
              $wall > 0
                ? $this->t('@percent% of @wall ms', [
                  '@percent' => (int) round($cache / $wall * 100),
                  '@wall' => Localised::number($wall, 1),
                ])
                : '',
            ),
          ],
          [
            'data' => $this->buildStacked(
              Localised::number((int) ($totals['round_trips'] ?? 0)) . (!empty($totals['estimated']) ? '*' : ''),
              $this->t('@remote over the network', ['@remote' => Localised::number((int) ($totals['remote'] ?? 0))]),
            ),
          ],
          ($totals['hit_rate'] ?? NULL) === NULL ? '—' : $totals['hit_rate'] . '%',
        ],
      ];
    }

    $build['samples'] = $this->scrollTable(
      [
        $this->t('Status'),
        $this->t('When'),
        $this->t('Page'),
        $this->t('Who'),
        $this->header($this->t('Time in cache'), $this->t('How long this page spent inside cache calls, and what share of the whole page that was.')),
        $this->header($this->t('Trips to the cache'), $this->t('How many times the page had to leave PHP and ask a cache server for something. Reads served from memory inside this process never leave, so they cost no trip — they do cost a little time, and the request detail breaks that out.')),
        $this->header($this->t('Reads that found data'), $this->t('The share of reads that returned real data. Signposts pointing at another cache entry do not count as data.')),
      ],
      $rows,
    );

    $build['export'] = $this->buildExportLink(
      Url::fromRoute('cache_lens.export'),
      $this->t('Export everything as JSON'),
      $this->t('One file with every sample, the medians per page, the configuration audit and a description of what each field means, so a script, a spreadsheet or a language model can read it without having to guess. The per-call list is left out to keep the file small; add ?detail=full to the address for everything.'),
    );

    $build['storage'] = [
      '#type' => 'inline_template',
      '#template' => '<p class="cache-lens-footnote">{{ storage }}<br>{{ pagecache }}</p>',
      '#context' => [
        'storage' => $this->t('Stored in @storage.', ['@storage' => $this->storage->describe()]),
        'pagecache' => $this->t('Pages answered by the internal page cache never reach Drupal, so they leave no sample. Add a unique query string to force a real page build.'),
      ],
    ];

    return $build;
  }

  /**
   * Builds a download link with its own explanation.
   *
   * @param \Drupal\Core\Url $url
   *   Where the file is served from.
   * @param mixed $label
   *   The link text.
   * @param mixed $description
   *   What the file contains and what it is for.
   *
   * @return array
   *   A render array.
   */
  private function buildExportLink(Url $url, $label, $description): array {
    return [
      '#type' => 'inline_template',
      '#template' => <<<'TWIG'
        <p class="cache-lens-export">
          <a href="{{ url }}" class="button">{{ label }}</a>
          <span class="cache-lens-footnote">{{ description }}</span>
        </p>
      TWIG,
      '#context' => [
        'url' => $url->toString(),
        'label' => $label,
        'description' => $description,
      ],
    ];
  }

  /**
   * Renders one request in full.
   *
   * @param string $sample
   *   The sample identifier.
   *
   * @return array
   *   A render array.
   */
  public function sample(string $sample): array {
    $data = $this->storage->load($sample);
    if ($data === NULL) {
      throw new NotFoundHttpException();
    }

    $stored = $this->storage->listSummaries(RouteAggregator::DEFAULT_WINDOW);
    $baseline = $this->aggregator->baselineFor($stored, (string) ($data['route'] ?? ''), (string) ($data['path'] ?? ''));
    $verdict = $this->diagnosis->diagnose($data, $baseline);

    return [
      '#attached' => ['library' => ['cache_lens/report']],
      'back' => [
        '#type' => 'link',
        '#title' => $this->t('← All samples'),
        '#url' => Url::fromRoute('cache_lens.report'),
        '#attributes' => ['class' => ['cache-lens-back']],
      ],
      'verdict' => $this->buildVerdict($verdict),
      'meta' => $this->buildMeta($data),
      'headline' => $this->buildHeadline($data),
      'comparison' => $this->buildComparison($data, $baseline),
      'time' => $this->buildTimeSection($data),
      // Deliberately not filed under advanced detail: it is the only figure
      // here that was measured rather than derived, so it is what tells the
      // reader how much to trust everything above it.
      'verification' => $this->buildVerificationSection($data),
      'advanced' => $this->buildAdvancedSection($data),
      'export' => $this->buildExportLink(
        Url::fromRoute('cache_lens.export_sample', ['sample' => $sample]),
        $this->t('Export this request as JSON'),
        $this->t('Everything on this page plus the verdict, the medians of this page and the configuration audit, with a description of every field.'),
      ),
      'glossary' => $this->buildGlossary(),
    ];
  }

  /**
   * Renders every sample of each page together.
   *
   * @return array
   *   A render array.
   */
  public function route(): array {
    $query = $this->requestStack->getCurrentRequest()?->query;
    $wanted = (string) ($query?->get('route', '') ?? '');
    $path = (string) ($query?->get('path', '') ?? '');

    $groups = $this->aggregator->byRoute($this->aggregator->pagesOnly($this->storage->listSummaries(RouteAggregator::DEFAULT_WINDOW)));

    if ($wanted !== '' || $path !== '') {
      $key = $wanted !== '' ? $wanted : $path;
      $groups = array_values(array_filter(
        $groups,
        static fn (array $group): bool => ($group['route'] !== '' ? $group['route'] : $group['path']) === $key,
      ));
    }

    $rows = [];
    foreach ($groups as $group) {
      $rows[] = [
        [
          'data' => $this->buildStacked($group['path'] !== '' ? $group['path'] : '/', $group['route']),
          'class' => ['cache-lens-cell-page'],
        ],
        $group['samples'],
        [
          'data' => $this->buildStacked(
            Localised::milliseconds($group['median_cache_ms']),
            $this->t('of @wall ms', ['@wall' => Localised::number((float) $group['median_wall_ms'], 1)]),
          ),
        ],
        [
          'data' => $this->buildStacked(
            Localised::number($group['median_round_trips']),
            $this->t('worst @n', ['@n' => Localised::number($group['worst_round_trips'])]),
          ),
        ],
        $group['median_hit_rate'] === NULL ? '—' : $group['median_hit_rate'] . '%',
        // Wrapped in a data key: a bare render array in a table cell is read
        // as the cell's attributes, and the Url object inside it then fails to
        // cast to a string.
        // The slowest sample, which is not the same one as the busiest: this
        // link used to open the request with the most round trips while
        // calling it the slowest.
        [
          'data' => $group['slowest_id'] !== ''
            ? Link::createFromRoute($this->t('slowest'), 'cache_lens.sample', ['sample' => $group['slowest_id']])->toRenderable()
            : ['#markup' => ''],
        ],
      ];
    }

    return [
      '#attached' => ['library' => ['cache_lens/report']],
      'table' => $this->scrollTable(
        [
          $this->t('Page'),
          $this->header($this->t('Samples'), $this->t('How many requests to this page have been recorded. Below three, treat the figures as provisional.')),
          $this->t('Time in cache'),
          $this->t('Trips to the cache'),
          $this->t('Reads that found data'),
          '',
        ],
        $rows,
        $this->t('No samples yet.'),
      ),
    ];
  }

  /**
   * Renders the configuration audit.
   *
   * @return array
   *   A render array.
   */
  public function audit(): array {
    $labels = [
      AuditFinding::CRITICAL => $this->t('Costing time'),
      AuditFinding::WARNING => $this->t('Worth checking'),
      AuditFinding::INFO => $this->t('Information'),
      AuditFinding::OK => $this->t('Correct'),
    ];

    $items = [];
    foreach ($this->configurationAudit->run() as $finding) {
      $items[] = [
        '#type' => 'inline_template',
        '#template' => <<<'TWIG'
          <div class="cache-lens-finding cache-lens-finding--{{ severity }}">
            <div class="cache-lens-finding__head">
              <span class="cache-lens-badge cache-lens-badge--{{ severity }}">{{ label }}</span>
              <h3>{{ title }}</h3>
            </div>
            <p>{{ summary }}</p>
            {% if evidence %}<p class="cache-lens-evidence"><code>{{ evidence }}</code></p>{% endif %}
            {% if remedy %}<p class="cache-lens-remedy">{{ remedy }}</p>{% endif %}
          </div>
        TWIG,
        '#context' => [
          'severity' => $finding->severity,
          'label' => $labels[$finding->severity] ?? $finding->severity,
          'title' => $finding->title,
          'summary' => $finding->summary,
          'evidence' => $finding->evidence,
          'remedy' => $finding->remedy,
        ],
      ];
    }

    return [
      '#attached' => ['library' => ['cache_lens/report']],
      'findings' => $items,
      'inventory' => $this->buildInventory(),
    ];
  }

  /**
   * Builds the verdict banner.
   *
   * @param \Drupal\cache_lens\Report\Diagnosis $verdict
   *   The verdict.
   *
   * @return array
   *   A render array.
   */
  private function buildVerdict(Diagnosis $verdict): array {
    $action = $verdict->action;
    if ($verdict->route !== '' && $action !== '') {
      $action = $this->t('@action <a href=":url">Open it</a>.', [
        '@action' => $action,
        ':url' => Url::fromRoute($verdict->route)->toString(),
      ]);
    }

    return [
      '#type' => 'inline_template',
      '#template' => <<<'TWIG'
        <div class="cache-lens-verdict cache-lens-verdict--{{ level }}">
          <span class="cache-lens-verdict__chip">{{ label }}</span>
          <div class="cache-lens-verdict__body">
            <h2>{{ headline }}</h2>
            {% if detail %}<p>{{ detail }}</p>{% endif %}
            {% if action %}<p class="cache-lens-verdict__action">{{ action }}</p>{% endif %}
          </div>
        </div>
      TWIG,
      '#context' => [
        'level' => $verdict->level,
        'label' => $this->levelLabel($verdict->level),
        'headline' => $verdict->headline,
        'detail' => $verdict->detail,
        'action' => $action,
      ],
    ];
  }

  /**
   * Builds the small verdict chip used in the sample list.
   *
   * @param \Drupal\cache_lens\Report\Diagnosis $verdict
   *   The verdict.
   *
   * @return array
   *   A render array.
   */
  private function buildChip(Diagnosis $verdict): array {
    return [
      '#type' => 'inline_template',
      '#template' => '<span class="cache-lens-chip cache-lens-chip--{{ level }}" title="{{ headline }}">{{ label }}</span>',
      '#context' => [
        'level' => $verdict->level,
        'label' => $this->levelLabel($verdict->level),
        'headline' => $verdict->headline,
      ],
    ];
  }

  /**
   * Builds the request identity block.
   *
   * @param array $data
   *   The sample.
   *
   * @return array
   *   A render array.
   */
  private function buildMeta(array $data): array {
    return [
      '#type' => 'inline_template',
      '#template' => <<<'TWIG'
        <div class="cache-lens-meta">
          <h2>{{ path }}</h2>
          <dl>
            <dt>{{ 'Route'|t }}</dt><dd>{{ route ?: '—' }}</dd>
            <dt>{{ 'Visitor'|t }}</dt><dd>{{ user }}</dd>
            <dt>{{ 'Response'|t }}</dt><dd>{{ method }} {{ status }}</dd>
            <dt>{{ 'Drupal'|t }}</dt><dd>{{ version }}</dd>
          </dl>
        </div>
      TWIG,
      '#context' => [
        'path' => $data['path'] ?: '/',
        'route' => $data['route'] ?? '',
        'user' => $data['authenticated']
          ? $this->t('signed in (uid @uid)', ['@uid' => $data['uid'] ?? 0])
          : $this->t('anonymous visitor'),
        'method' => $data['method'] ?? '',
        'status' => $data['status'] ?? '',
        'version' => $data['core_version'] ?? '',
      ],
    ];
  }

  /**
   * Builds the three headline numbers.
   *
   * @param array $data
   *   The sample.
   *
   * @return array
   *   A render array.
   */
  private function buildHeadline(array $data): array {
    $totals = $data['totals'] ?? [];
    $wall = (float) ($data['wall_ms'] ?? 0);
    $cache = (float) ($data['cache_ms'] ?? 0);

    $cards = [
      [
        'label' => $this->t('Time in cache'),
        'value' => Localised::milliseconds($cache),
        'note' => $wall > 0
          ? $this->t('@percent% of the @wall ms this page took', [
            '@percent' => (int) round($cache / $wall * 100),
            '@wall' => Localised::number($wall, 1),
          ])
          : '',
        'help' => $this->t('Measured inside the cache calls themselves: waiting on the network plus reading from memory in this process.'),
        'accent' => TRUE,
      ],
      [
        'label' => $this->t('Trips to the cache'),
        'value' => Localised::number((int) ($totals['round_trips'] ?? 0)) . (!empty($totals['estimated']) ? '*' : ''),
        // Not "for free". Those calls never leave the process, which is what
        // makes them cheap, but they are not free: on a site with chained bins
        // they were measured at between 38% and 49% of the whole cache budget,
        // and the legend just below this card prices them. Two figures a
        // reader can see at once have to agree.
        'note' => $this->t('@remote over the network · @db to the database · @local more answered without leaving this process (@local_ms)', [
          '@remote' => Localised::number((int) ($totals['remote'] ?? 0)),
          '@db' => Localised::number((int) ($totals['db'] ?? 0)),
          '@local' => Localised::number((int) ($totals['local'] ?? 0)),
          '@local_ms' => Localised::milliseconds((float) ($data['local_ms'] ?? 0)),
        ]),
        'help' => $this->t('Each trip is one time the page had to leave PHP. Together they waited @network; that figure and the in-process one are broken out under "Where the time went" below. Trips mostly happen one after another, so the count is what decides how much slower this page gets if the cache ever moves further away.', [
          '@network' => Localised::milliseconds((float) ($data['network_ms'] ?? 0)),
        ]),
        'accent' => FALSE,
      ],
      [
        'label' => $this->t('Reads that found data'),
        'value' => ($totals['hit_rate'] ?? NULL) === NULL ? '—' : $totals['hit_rate'] . '%',
        'note' => (int) ($totals['redirects'] ?? 0) > 0
          ? $this->t('@n further reads returned a signpost to another entry, not data', ['@n' => Localised::number((int) $totals['redirects'])])
          : $this->t('@reads entries read · @writes written', [
            '@reads' => Localised::number((int) ($totals['reads'] ?? 0)),
            '@writes' => Localised::number((int) ($totals['writes'] ?? 0)),
          ]),
        'help' => $this->t('A low figure is normal on a cold cache and a problem on a warm one. Load the page twice and compare.'),
        'accent' => FALSE,
      ],
    ];

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['cache-lens-cards']],
      'items' => array_map(
        fn (array $card): array => [
          '#type' => 'inline_template',
          '#template' => <<<'TWIG'
            <div class="cache-lens-card{{ accent ? ' cache-lens-card--accent' : '' }}">
              <span class="cache-lens-card__label"><abbr title="{{ help }}">{{ label }}</abbr></span>
              <span class="cache-lens-card__value">{{ value }}</span>
              <span class="cache-lens-card__note">{{ note }}</span>
            </div>
          TWIG,
          '#context' => $card,
        ],
        $cards,
      ),
    ];
  }

  /**
   * Puts one sample in the context of its own page's history.
   *
   * @param array $data
   *   The sample.
   * @param array|null $baseline
   *   The route baseline, when there is enough history.
   *
   * @return array
   *   A render array.
   */
  private function buildComparison(array $data, ?array $baseline): array {
    if ($baseline === NULL) {
      return [
        '#type' => 'inline_template',
        '#template' => '<p class="cache-lens-context">{{ text }}</p>',
        '#context' => [
          'text' => $this->t('This is one request. Load the same page a few more times before concluding anything from it — page timings move around on their own.'),
        ],
      ];
    }

    $key = ($data['route'] ?? '') !== '' ? ['route' => $data['route']] : ['path' => $data['path'] ?? '/'];

    return [
      '#type' => 'inline_template',
      '#template' => '<p class="cache-lens-context">{{ text }} <a href="{{ url }}">{{ link }}</a></p>',
      '#context' => [
        'text' => $this->t('This page has @n samples. Typical: @median trips and @ms ms in cache. This request: @trips trips.', [
          '@n' => $baseline['samples'],
          '@median' => Localised::number((int) $baseline['round_trips']),
          '@ms' => Localised::number((float) $baseline['cache_ms'], 1),
          '@trips' => Localised::number((int) ($data['totals']['round_trips'] ?? 0)),
        ]),
        'url' => Url::fromRoute('cache_lens.route', [], ['query' => $key])->toString(),
        'link' => $this->t('See them all'),
      ],
    ];
  }

  /**
   * Builds the second tier: where the time went, and the main bins.
   *
   * @param array $data
   *   The sample.
   *
   * @return array
   *   A render array.
   */
  private function buildTimeSection(array $data): array {
    $section = [
      '#type' => 'details',
      '#title' => $this->t('Where the time went'),
      '#open' => TRUE,
    ];

    $wall = (float) ($data['wall_ms'] ?? 0);
    $cache = (float) ($data['cache_ms'] ?? 0);
    $network = (float) ($data['network_ms'] ?? 0);
    $local = (float) ($data['local_ms'] ?? 0);

    if ($wall > 0) {
      $section['bar'] = [
        '#type' => 'inline_template',
        '#template' => <<<'TWIG'
          <div class="cache-lens-budget">
            <div class="cache-lens-budget__bar">
              <div class="cache-lens-budget__network" style="width: {{ network_pc }}%"></div>
              <div class="cache-lens-budget__local" style="width: {{ local_pc }}%"></div>
            </div>
            <ul class="cache-lens-budget__legend">
              <li><span class="cache-lens-swatch cache-lens-swatch--network"></span>
                {{ 'Waiting on the network'|t }}: <strong>{{ network }}</strong></li>
              <li><span class="cache-lens-swatch cache-lens-swatch--local"></span>
                {{ 'Reading caches in this process'|t }}: <strong>{{ local }}</strong></li>
              <li><span class="cache-lens-swatch cache-lens-swatch--rest"></span>
                {{ 'Everything else'|t }}: <strong>{{ rest }}</strong></li>
            </ul>
            <p class="cache-lens-footnote">{{ hint }}</p>
          </div>
        TWIG,
        '#context' => [
          'network_pc' => min(100, (int) round($network / $wall * 100)),
          'local_pc' => min(100, (int) round($local / $wall * 100)),
          // Through the same formatter as every other duration on the page. A
          // Spanish reader shown "1234.5 ms" here and "1.234,5 ms" in the card
          // above reads the first as one and a bit, wrong by a factor of a
          // thousand, in the one section that says where the time went.
          'network' => Localised::milliseconds($network),
          'local' => Localised::milliseconds($local),
          'rest' => Localised::milliseconds((float) ($data['unaccounted_ms'] ?? round($wall - $cache, 1))),
          'hint' => $this->timeHint($cache, $wall, (int) ($data['totals']['round_trips'] ?? 0)),
        ],
      ];
    }

    // Sorted by time, because this section is about time. The stored order is
    // by round trips, which is the module's currency everywhere else and is
    // what the "heavy" verdict points at — but under a heading that says
    // "where the time went", above a column of milliseconds, it put the bin
    // costing 2.3 ms first and the one costing 3.3 ms fifth, and called the
    // list "the most expensive".
    $byTime = $data['bins'] ?? [];
    usort($byTime, static fn (array $a, array $b): int => $b['ms'] <=> $a['ms'] ?: $b['round_trips'] <=> $a['round_trips']);

    $rows = [];
    foreach (array_slice($byTime, 0, 6) as $bin) {
      $rows[] = [
        ['data' => $bin['bin'], 'class' => ['cache-lens-strong']],
        $bin['backend'] !== '' ? $bin['backend'] : $this->localityLabel($bin['locality'] ?? ''),
        Localised::number((int) $bin['round_trips']) . (!empty($bin['estimated']) ? '*' : ''),
        Localised::milliseconds($bin['ms']),
        $bin['hit_rate'] === NULL ? '—' : $bin['hit_rate'] . '%',
        $this->binNote($bin),
      ];
    }

    $section['bins'] = $this->scrollTable(
      [
        $this->header($this->t('Cache'), $this->t('Drupal splits its cache into named areas called bins. Each holds a different kind of data. The "cache tags" row is not a bin: it is the cost of checking whether cached entries are still valid, which happens inside the reads above and is listed separately so it is not blamed on them.')),
        $this->t('Stored in'),
        $this->t('Trips'),
        $this->t('Time'),
        $this->t('Reads that found data'),
        $this->t('Note'),
      ],
      $rows,
      $this->t('No cache operations recorded.'),
    );

    if (count($data['bins'] ?? []) > 6) {
      $section['more'] = [
        '#type' => 'inline_template',
        '#template' => '<p class="cache-lens-footnote">{{ text }}</p>',
        '#context' => [
          'text' => $this->t('Showing the 6 that cost the most time, of @n. The rest are in the advanced detail below.', ['@n' => count($data['bins'])]),
        ],
      ];
    }

    return $section;
  }

  /**
   * Builds the third tier: everything, collapsed.
   *
   * @param array $data
   *   The sample.
   *
   * @return array
   *   A render array.
   */
  private function buildAdvancedSection(array $data): array {
    return [
      '#type' => 'details',
      '#title' => $this->t('Advanced detail'),
      '#open' => FALSE,
      'bins' => $this->buildFullBinTable($data),
      'tags' => $this->buildTagSection($data),
      'lookups' => $this->buildLookupSection($data),
      'contexts' => $this->buildContextSection($data),
      'operations' => $this->buildOperationSection($data),
    ];
  }

  /**
   * Shows what the cache server itself reported, next to what was counted.
   *
   * @param array $data
   *   The sample.
   *
   * @return array
   *   A render array.
   */
  private function buildVerificationSection(array $data): array {
    $verification = $data['verification'] ?? NULL;
    if ($verification === NULL) {
      return [];
    }

    $rows = [];
    foreach ($verification['by_command'] as $command => $calls) {
      $rows[] = [strtoupper($command), Localised::number($calls)];
    }

    $trips = (int) ($data['totals']['round_trips'] ?? 0);

    return [
      '#type' => 'details',
      '#title' => $this->t('Checked against @server itself', ['@server' => $verification['server']]),
      '#open' => TRUE,
      'total' => [
        '#type' => 'inline_template',
        '#template' => '<p class="cache-lens-footnote">{{ text }}</p>',
        '#context' => [
          'text' => $this->t('This page made @trips trips in total. The comparison below covers only the ones that went to @server.', [
            '@trips' => Localised::number($trips),
            '@server' => $verification['server'],
          ]),
        ],
      ],
      'body' => [
        '#type' => 'inline_template',
        '#template' => <<<'TWIG'
          <div class="cache-lens-tags{{ warn ? ' cache-lens-tags--warn' : '' }}">
            <p>{{ intro }}</p>
            <dl>
              <dt>{{ counted_label }}</dt><dd>{{ counted }}</dd>
              <dt>{{ commands_label }}</dt><dd>{{ commands }}</dd>
              <dt>{{ 'Difference'|t }}</dt><dd>{{ unexplained }}</dd>
              <dt>{{ bytes_label }}</dt><dd>{{ bytes }}</dd>
              <dt>{{ 'Measurement was isolated'|t }}</dt><dd>{{ isolated }}</dd>
            </dl>
            <p class="cache-lens-footnote">{{ caveat }}</p>
          </div>
        TWIG,
        '#context' => [
          'intro' => $this->t('Every other number here is worked out from the operation and the backend. This one is not: it is what the server says it did, so it is the check on everything else.'),
          // Named for what it actually is. The headline count includes trips to
          // the database and to any backend the probe cannot see, so labelling
          // this one "trips counted" put two different numbers on the same page
          // under names that promised they were the same.
          'counted_label' => $this->t('Of those, trips to @server', ['@server' => $verification['server']]),
          'commands_label' => $this->t('Commands @server executed', ['@server' => $verification['server']]),
          'counted' => Localised::number($verification['counted']),
          'commands' => Localised::number($verification['commands']),
          'unexplained' => $verification['unexplained'] > 0
            ? $this->t('@n commands not accounted for', ['@n' => Localised::number($verification['unexplained'])])
            : $this->t('none: everything the server did was accounted for'),
          // The size of what crossed the network, which the trip count says
          // nothing about. It is the figure that moves when payload
          // compression is turned on, and the one that decides whether
          // compressing was worth the CPU.
          'bytes_label' => $this->t('Data carried to and from @server', ['@server' => $verification['server']]),
          'bytes' => $this->t('@out sent to this page, @in received from it', [
            '@out' => Localised::bytes((int) ($verification['bytes_out'] ?? 0)),
            '@in' => Localised::bytes((int) ($verification['bytes_in'] ?? 0)),
          ]),
          'isolated' => $verification['isolated']
            ? $this->t('yes, one client was connected')
            : $this->t('no, @n clients were connected', ['@n' => $verification['clients']]),
          'warn' => !$verification['isolated'],
          'caveat' => $verification['isolated']
            ? $this->t('The two should be close, and on a page that only reads and writes caches they normally match exactly. A gap means traffic Cache Lens never saw: the cache built during start-up before this module exists, or — if the redis module also handles your locks and flood control — the commands those issue, which are not cache operations and never reach this module.')
            : $this->t('The server counts commands for every connection, so this figure includes anything else that talked to it while the page was building. Treat it as an upper bound; profile with a single client for an exact reading.'),
        ],
      ],
      'commands' => $this->scrollTable(
        [$this->t('Command'), $this->t('Times executed')],
        $rows,
        $this->t('The server reported no commands.'),
      ),
    ];
  }

  /**
   * Builds the complete per bin table.
   *
   * @param array $data
   *   The sample.
   *
   * @return array
   *   A render array.
   */
  private function buildFullBinTable(array $data): array {
    $rows = [];
    foreach ($data['bins'] ?? [] as $bin) {
      $rows[] = [
        ['data' => $bin['bin'], 'class' => ['cache-lens-strong']],
        $bin['backend'] !== '' ? $bin['backend'] : $this->localityLabel($bin['locality'] ?? ''),
        Localised::number((int) $bin['ops']),
        Localised::number((int) $bin['reads']),
        Localised::number((int) $bin['writes']),
        $bin['hit_rate'] === NULL ? '—' : $bin['hit_rate'] . '%',
        $bin['chained'] ? Localised::number((int) $bin['l1_hits']) : '—',
        $bin['chained'] ? Localised::number((int) $bin['l2_hits']) : '—',
        [
          'data' => $bin['chained'] ? Localised::number((int) $bin['l1_stale']) : '—',
          'class' => $bin['chained'] && $bin['l1_stale'] > 0 ? ['cache-lens-warn'] : [],
        ],
        ['data' => Localised::number((int) $bin['round_trips']), 'class' => ['cache-lens-strong']],
        Localised::number((int) $bin['remote']),
        Localised::number((int) $bin['db']),
        Localised::milliseconds($bin['network_ms']),
        Localised::milliseconds($bin['local_ms']),
      ];
    }

    return [
      '#type' => 'details',
      '#title' => $this->t('Every cache, every column'),
      '#open' => TRUE,
      'table' => $this->scrollTable(
        [
          $this->header($this->t('Cache'), $this->t('The "cache tags" row is not a bin but the cost of checking whether cached entries are still valid. It reads and writes nothing itself, so those columns are empty for it.')),
          $this->t('Stored in'),
          $this->header($this->t('Calls'), $this->t('Calls made to a backend. A two-tier cache records one call per tier, so this is larger than the number of things the page asked for.')),
          $this->header($this->t('Read'), $this->t('Cache entries the page asked for.')),
          $this->header($this->t('Written'), $this->t('Cache entries the page stored.')),
          $this->t('Found data'),
          $this->header($this->t('Found in memory'), $this->t("Entries this server's own memory still held. Not all of them were used: any written before the last change to this cache were thrown away, which is the next column but one.")),
          $this->header($this->t('From the server'), $this->t('Entries fetched from the shared cache over the network.')),
          $this->header($this->t('Memory copy discarded'), $this->t("Found in this server's memory but too old to trust, so fetched again. A write to this cache makes every server's memory copy untrustworthy at once.")),
          $this->t('Trips'),
          $this->t('Network'),
          $this->t('Database'),
          $this->t('Network time'),
          $this->t('In-process time'),
        ],
        $rows,
      ),
    ];
  }

  /**
   * Builds the cache tag validation section.
   *
   * @param array $data
   *   The sample.
   *
   * @return array
   *   A render array.
   */
  private function buildTagSection(array $data): array {
    $checksums = $data['checksums'] ?? [];
    if ((int) ($checksums['count'] ?? 0) === 0) {
      return [];
    }

    $provider = (string) ($checksums['provider'] ?? '');

    return [
      '#type' => 'details',
      '#title' => $this->t('Checking what is still valid'),
      '#open' => FALSE,
      'body' => [
        '#type' => 'inline_template',
        '#template' => <<<'TWIG'
          <div class="cache-lens-tags{{ warn ? ' cache-lens-tags--warn' : '' }}">
            <p>{{ intro }}</p>
            <dl>
              <dt>{{ 'Checks'|t }}</dt><dd>{{ count }}</dd>
              <dt>{{ 'Of which left the process'|t }}</dt><dd>{{ queries }}</dd>
              <dt>{{ 'Labels checked'|t }}</dt><dd>{{ tags }}</dd>
              <dt>{{ 'Time'|t }}</dt><dd>{{ ms }}</dd>
              <dt>{{ 'Handled by'|t }}</dt><dd><code>{{ provider ?: 'not built this request'|t }}</code></dd>
            </dl>
            {% if warn %}<p class="cache-lens-remedy">{{ remedy }}</p>{% endif %}
          </div>
        TWIG,
        '#context' => [
          'intro' => $this->t('Drupal labels cache entries so it can discard them in groups. Before trusting an entry it checks whether its labels are still valid, and that check happens inside the cache read timed above.'),
          'provider' => $provider,
          'count' => Localised::number((int) $checksums['count']),
          'queries' => Localised::number((int) $checksums['queries']),
          'tags' => Localised::number((int) $checksums['tags']),
          'ms' => Localised::milliseconds((float) $checksums['ms']),
          'warn' => str_contains($provider, 'DatabaseCacheTagsChecksum') && (int) ($data['totals']['remote'] ?? 0) > 0,
          'remedy' => $this->t('Your caches are on a remote server but this record is in the database, so its cost is charged to whichever cache triggered it. The configuration audit has the line that fixes it.'),
        ],
      ],
    ];
  }

  /**
   * Builds the logical lookup section.
   *
   * @param array $data
   *   The sample.
   *
   * @return array
   *   A render array.
   */
  private function buildLookupSection(array $data): array {
    $hot = $data['hot_lookups'] ?? [];
    if ($hot === []) {
      return [];
    }

    $rows = [];
    foreach ($hot as $entry) {
      // Reading and writing are shown apart rather than added together. The
      // "each" column has always been reads divided by lookups, so printing
      // their sum beside it produced a row whose own arithmetic did not work:
      // one lookup, two trips, "1.0 each".
      $readTrips = (int) ($entry['read_trips'] ?? 0);
      $writeTrips = max(0, (int) $entry['round_trips'] - $readTrips);

      $rows[] = [
        ['data' => $entry['keys'], 'class' => ['cache-lens-cid']],
        $entry['bin'],
        Localised::number((int) $entry['count']),
        Localised::number((int) $entry['hits']),
        ['data' => Localised::number($readTrips), 'class' => ['cache-lens-strong']],
        Localised::number($writeTrips),
        // Marked above two, not at two. With VariationCache almost every
        // cached fragment costs exactly 2.0 — one signpost followed, then the
        // read — so marking that as a problem painted the normal path red, in
        // the same red as a failed read, and a column that is all red says
        // nothing. Amber, because more hops than usual is worth noticing and
        // is not a fault.
        [
          'data' => Localised::number((float) $entry['amplification'], 1) . '×',
          'class' => (float) $entry['amplification'] > 2.0 ? ['cache-lens-notice'] : [],
        ],
        (int) $entry['redirect_steps'],
        $entry['contexts'] === [] ? '—' : implode(', ', $entry['contexts']),
      ];
    }

    return [
      '#type' => 'details',
      '#title' => $this->t('Page fragments looked up'),
      '#open' => FALSE,
      'help' => [
        '#type' => 'inline_template',
        '#template' => '<p class="cache-lens-footnote">{{ text }}</p>',
        '#context' => [
          'text' => $this->t('Drupal caches a page in fragments. When a fragment varies by something — language, permissions, the URL — it stores a signpost pointing at the right copy, and following that signpost is an extra trip that cannot start until the first one answers. A fragment looked up many times in one page is usually the cheaper thing to fix.'),
        ],
      ],
      'table' => $this->scrollTable(
        [
          $this->t('Fragment'),
          $this->t('Cache'),
          $this->header($this->t('Looked up'), $this->t('How many times this page asked for the fragment. Storing it counts as a lookup too, because Drupal has to walk the same signposts before it can write.')),
          $this->t('Found'),
          $this->header($this->t('Trips to find it'), $this->t('Trips spent reading. This is the number divided by "Looked up" to get the column after next.')),
          $this->header($this->t('Trips to store it'), $this->t('Trips spent writing the fragment back. Shown apart from reading because only reading is amplified by signposts.')),
          $this->header($this->t('Trips each'), $this->t('"Trips to find it" divided by "Looked up". Two is the normal cost of a fragment that varies by something: one signpost followed, then the read. Above two means a longer chain.')),
          // Renamed: the cell holds signpost hops, which are trips, and
          // calling them lookups collided with the "Looked up" column two
          // places to the left. A reader who added the two together got a
          // number that meant nothing.
          $this->header($this->t('Signpost hops'), $this->t('The most that any single lookup of this fragment had to follow. Each hop is an extra trip that cannot start until the previous one has answered.')),
          $this->header($this->t('Varies by'), $this->t('Each of these makes Drupal store a separate copy of the fragment.')),
        ],
        $rows,
      ),
    ];
  }

  /**
   * Builds the observed cache context section.
   *
   * @param array $data
   *   The sample.
   *
   * @return array
   *   A render array.
   */
  private function buildContextSection(array $data): array {
    $contexts = $data['contexts'] ?? [];
    if ($contexts === []) {
      return [];
    }

    $rows = [];
    foreach ($contexts as $entry) {
      $rows[] = [
        $entry['context'],
        Localised::number((int) $entry['lookups']),
        Localised::number((int) $entry['elements']),
      ];
    }

    return [
      '#type' => 'details',
      '#title' => $this->t('What this page varies by'),
      '#open' => FALSE,
      'table' => $this->scrollTable(
        [$this->t('Varies by'), $this->t('Lookups'), $this->t('Distinct fragments')],
        $rows,
      ),
    ];
  }

  /**
   * Builds the raw operation list.
   *
   * @param array $data
   *   The sample.
   *
   * @return array
   *   A render array.
   */
  private function buildOperationSection(array $data): array {
    $operations = $data['operations'] ?? [];
    if ($operations === []) {
      return [];
    }

    $rows = [];
    foreach ($operations as $op) {
      $outcome = $this->describeOutcome($op);
      $rows[] = [
        'data' => [
          ['data' => $op['cid'] !== '' ? $op['cid'] : '—', 'class' => ['cache-lens-cid']],
          $op['bin'],
          $this->operationLabel($op),
          $op['tier'] !== '' ? $this->tierLabel($op['tier']) : '—',
          ['data' => $outcome['label'], 'class' => $outcome['class']],
          (int) $op['round_trips'],
          Localised::milliseconds($op['ms']),
        ],
        'class' => ['cache-lens-op'],
      ];
    }

    return [
      '#type' => 'details',
      '#title' => $this->t('Every call, in order (@count shown)', ['@count' => count($operations)]),
      '#open' => FALSE,
      'filter' => [
        '#type' => 'textfield',
        '#title' => $this->t('Filter'),
        // Set by hand because this element never passes through the form
        // builder, which is the only place core assigns one. Without it the
        // label has no "for", so a screen reader announces an unnamed text
        // field — and this is the page's only interactive control.
        '#id' => 'cache-lens-op-filter',
        '#attributes' => [
          'class' => ['cache-lens-op-filter'],
          'placeholder' => $this->t('Type to filter…'),
          'autocomplete' => 'off',
        ],
      ],
      'table' => $this->scrollTable(
        [
          $this->t('Cache entry'),
          $this->t('Cache'),
          $this->t('What it did'),
          $this->t('Tier'),
          $this->t('Result'),
          $this->t('Trips'),
          $this->t('Time'),
        ],
        $rows,
        NULL,
        ['cache-lens-table--ops'],
      ),
    ];
  }

  /**
   * Builds the glossary shown at the foot of the detail page.
   *
   * @return array
   *   A render array.
   */
  private function buildGlossary(): array {
    $terms = [
      (string) $this->t('Trip to the cache') => $this->t('One time the page had to leave PHP and ask a cache server for something. This is what a remote cache bills for.'),
      (string) $this->t('Cache, or bin') => $this->t('Drupal splits its cache into named areas. "render" holds page fragments, "config" holds settings, "discovery" holds what Drupal knows about itself.'),
      (string) $this->t('Two-tier cache') => $this->t("A cache that keeps a copy in this server's own memory in front of the shared one. Reading that copy costs no trip and very little time; the catch is that any write makes every server's copy untrustworthy."),
      (string) $this->t('Memory copy discarded') => $this->t("The copy in this server's memory was there but too old to trust, so it was fetched again over the network. A high number means the near copy is not saving anything."),
      (string) $this->t('Signpost') => $this->t('When a fragment varies by language, permissions or the URL, Drupal stores a pointer to the right copy. Following it is an extra trip.'),
      (string) $this->t('Varies by') => $this->t('Each of these makes Drupal keep a separate copy of a fragment. The more there are, the more copies, and the less likely any one of them is ready when needed.'),
    ];

    $items = [];
    foreach ($terms as $term => $definition) {
      $items[] = [
        '#type' => 'inline_template',
        '#template' => '<strong>{{ term }}</strong> — {{ definition }}',
        '#context' => ['term' => $term, 'definition' => $definition],
      ];
    }

    return [
      '#type' => 'details',
      '#title' => $this->t('What these words mean'),
      '#open' => FALSE,
      'list' => ['#theme' => 'item_list', '#items' => $items],
    ];
  }

  /**
   * Builds the bin inventory table for the audit page.
   *
   * @return array
   *   A render array.
   */
  private function buildInventory(): array {
    $rows = [];
    foreach ($this->configurationAudit->getBinInventory() as $entry) {
      $rows[] = [
        $entry['bin'],
        $this->shortClass($entry['backend']),
        $this->localityLabel($entry['locality']),
        $entry['chained']
          ? $this->t('@l1 in front of @l2', [
            '@l1' => $this->shortClass($entry['l1']),
            '@l2' => $this->shortClass($entry['l2']),
          ])
          : '—',
      ];
    }

    return [
      '#type' => 'details',
      '#title' => $this->t('Where each cache is stored'),
      '#open' => TRUE,
      'table' => $this->scrollTable(
        [$this->t('Cache'), $this->t('Backend'), $this->t('Stored in'), $this->t('Tiers')],
        $rows,
        $this->t('No cache bins found.'),
      ),
    ];
  }

  /**
   * Builds the median strip shown above the sample list.
   *
   * @param array $overall
   *   The overall medians.
   *
   * @return array
   *   A render array.
   */
  private function buildMedianStrip(array $overall): array {
    if ($overall === []) {
      return [];
    }

    return [
      '#type' => 'inline_template',
      '#template' => '<p class="cache-lens-context">{{ text }} <a href="{{ url }}">{{ link }}</a></p>',
      '#context' => [
        // Two counts, so two plurals. Composed rather than interpolated into
        // one sentence, because formatPlural chooses one form from one number
        // and a site with a single sample was being told it had "1 samples
        // across 1 pages".
        'text' => $this->t('@counts. Typical request: @trips trips, @cache ms in cache, @wall ms in total. Judge any row against those.', [
          '@counts' => $this->formatPlural(
            (int) $overall['samples'],
            '1 sample across @pages',
            '@count samples across @pages',
            ['@pages' => $this->formatPlural((int) $overall['routes'], '1 page', '@count pages')],
          ),
          '@trips' => Localised::number($overall['median_round_trips']),
          '@cache' => Localised::number((float) $overall['median_cache_ms'], 1),
          '@wall' => Localised::number((float) $overall['median_wall_ms'], 1),
        ]),
        'url' => Url::fromRoute('cache_lens.route')->toString(),
        'link' => $this->t('Break it down by page'),
      ],
    ];
  }

  /**
   * Builds the first-run guidance shown when nothing is stored.
   *
   * @return array
   *   A render array.
   */
  private function buildEmptyState(): array {
    $settings = (array) Settings::get('cache_lens', []);

    if (!$this->storage->isAvailable()) {
      return [
        '#theme' => 'status_messages',
        '#message_list' => [
          'error' => [
            $this->t('Cache Lens cannot store anything: @storage is not usable in this process. Until that is fixed no sample will ever appear.', [
              '@storage' => $this->storage->describe(),
            ]),
          ],
        ],
      ];
    }

    if (empty($settings['enabled'])) {
      return $this->buildStatusBanner();
    }

    if ((int) ($settings['sample_rate'] ?? 0) < 1 && empty($settings['token'])) {
      return [
        '#theme' => 'status_messages',
        '#message_list' => [
          'warning' => [
            $this->t('Sampling is on but nothing is being selected: sample_rate is 0 and no token is set.'),
          ],
        ],
      ];
    }

    $base = $this->requestStack->getCurrentRequest()?->getSchemeAndHttpHost() ?? '';

    return [
      '#type' => 'inline_template',
      '#template' => <<<'TWIG'
        <div class="cache-lens-firstrun">
          <h2>{{ 'No samples yet. Here is how to get the first one.'|t }}</h2>
          <p>{{ intro }}</p>
          <ol>
            <li>{{ 'Open this address in a private window:'|t }} <code>{{ first }}</code></li>
            <li>{{ 'Then this one, the same page with a different query string:'|t }} <code>{{ second }}</code></li>
            <li>{{ 'Come back here. You should see two rows: the first cold, the second warm.'|t }}</li>
          </ol>
          <p class="cache-lens-footnote">{{ why }}</p>
        </div>
      TWIG,
      '#context' => [
        'intro' => $this->t('Sampling is on and storage works, so the likeliest reason there is nothing here is that the pages you loaded never reached Drupal.'),
        'first' => $base . '/?cachelens=1',
        'second' => $base . '/?cachelens=2',
        'why' => $this->t('An anonymous page with no query string is answered by the internal page cache before Drupal builds anything, so there is nothing to measure. A unique query string forces a real page build. Signed-in pages are never page cached, so browsing while logged in also works.'),
      ],
    ];
  }

  /**
   * Builds the banner shown when sampling is off.
   *
   * @return array
   *   A render array.
   */
  private function buildStatusBanner(): array {
    $settings = (array) Settings::get('cache_lens', []);
    if (!empty($settings['enabled'])) {
      return [];
    }

    return [
      '#theme' => 'status_messages',
      '#message_list' => [
        'warning' => [
          $this->t('Sampling is off, so no new samples are being collected. Add <code>$settings[\'cache_lens\'] = [\'enabled\' => TRUE, \'sample_rate\' => 1];</code> to settings.php. The <a href=":audit">configuration audit</a> needs no sampling and works right now.', [
            ':audit' => Url::fromRoute('cache_lens.audit')->toString(),
          ]),
        ],
      ],
    ];
  }

  /**
   * Wraps a table so a wide one scrolls inside its own box.
   *
   * @param array $header
   *   The table header.
   * @param array $rows
   *   The table rows.
   * @param mixed $empty
   *   The empty text, when the table can legitimately be empty.
   * @param array $classes
   *   Extra classes for the table.
   *
   * @return array
   *   A render array.
   */
  private function scrollTable(array $header, array $rows, $empty = NULL, array $classes = []): array {
    $table = [
      '#type' => 'table',
      '#attributes' => ['class' => array_merge(['cache-lens-table'], $classes)],
      '#header' => $header,
      '#rows' => $rows,
      '#prefix' => '<div class="cache-lens-scroll">',
      '#suffix' => '</div>',
    ];

    if ($empty !== NULL) {
      $table['#empty'] = $empty;
    }

    return $table;
  }

  /**
   * Builds a table header cell carrying its own definition.
   *
   * @param mixed $label
   *   The visible label.
   * @param mixed $help
   *   The definition, shown on hover.
   *
   * @return array
   *   A header cell.
   */
  private function header($label, $help): array {
    // Built as an element rather than interpolated into a template string.
    // Twig's autoescaping hands MarkupInterface through untouched, and a
    // translated string is one, so a definition containing a double quote —
    // four of them do — closed the title attribute at its first quote and the
    // rest of the sentence was parsed as stray attributes. The tooltip, which
    // is how every column in this report explains itself, vanished entirely.
    // Rendering through #attributes escapes for the attribute context and
    // keeps the translation lazy.
    return [
      'data' => [
        '#type' => 'html_tag',
        '#tag' => 'abbr',
        '#attributes' => ['title' => $help],
        '#value' => $label,
      ],
    ];
  }

  /**
   * Builds a two-line table cell.
   *
   * @param mixed $primary
   *   The main value.
   * @param mixed $secondary
   *   The supporting value.
   *
   * @return array
   *   A render array.
   */
  private function buildStacked($primary, $secondary): array {
    return [
      '#type' => 'inline_template',
      '#template' => '<span class="cache-lens-stacked"><strong>{{ primary }}</strong>{% if secondary %}<small>{{ secondary }}</small>{% endif %}</span>',
      '#context' => ['primary' => $primary, 'secondary' => $secondary],
    ];
  }

  /**
   * Builds the page cell of the sample list.
   *
   * @param array $summary
   *   The sample summary.
   *
   * @return array
   *   A render array.
   */
  private function buildPageCell(array $summary): array {
    return [
      '#type' => 'inline_template',
      '#template' => '<span class="cache-lens-stacked"><a href="{{ url }}">{{ path }}</a>{% if route %}<small>{{ route }}</small>{% endif %}</span>',
      '#context' => [
        'url' => Url::fromRoute('cache_lens.sample', ['sample' => $summary['id'] ?? ''])->toString(),
        'path' => ($summary['path'] ?? '') !== '' ? $summary['path'] : '/',
        'route' => $summary['route'] ?? '',
      ],
    ];
  }

  /**
   * Produces the short note shown next to a bin in the reduced table.
   *
   * @param array $bin
   *   The analysed bin.
   *
   * @return mixed
   *   The note, or an empty string.
   */
  private function binNote(array $bin) {
    if (!empty($bin['estimated'])) {
      return $this->t('estimated');
    }
    if (!empty($bin['chained']) && (int) $bin['l1_stale'] > 0) {
      return $this->t('@n memory copies discarded', ['@n' => Localised::number((int) $bin['l1_stale'])]);
    }
    if ((int) $bin['writes'] > (int) $bin['reads'] && (int) $bin['writes'] > 5) {
      return $this->t('mostly writing');
    }
    return '';
  }

  /**
   * Produces the sentence under the latency bar.
   *
   * @param float $cache
   *   Milliseconds spent in the cache.
   * @param float $wall
   *   Milliseconds the request took.
   * @param int $trips
   *   Round trips made.
   *
   * @return mixed
   *   The sentence.
   */
  private function timeHint(float $cache, float $wall, int $trips) {
    $share = $wall > 0 ? (int) round($cache / $wall * 100) : 0;

    if ($cache < 15.0) {
      return $this->t('The cache cost @ms ms here. Whatever else is slow on this page, it is not the cache.', ['@ms' => Localised::number($cache, 1)]);
    }
    if ($share < 35) {
      return $this->t('The cache cost @ms ms of @wall ms (@share%). Most of this page was built and rendered outside the cache — though @trips trips is still @trips chances to be slow when the network is having a bad day.', [
        '@ms' => Localised::number($cache, 1),
        '@wall' => Localised::number($wall, 1),
        '@share' => $share,
        '@trips' => Localised::number($trips),
      ]);
    }
    return $this->t('@share% of this page was spent waiting on the cache. This is the page to work on.', ['@share' => $share]);
  }

  /**
   * Describes the outcome of one operation.
   *
   * @param array $op
   *   The operation.
   *
   * @return array
   *   A label and the CSS classes to apply.
   */
  private function describeOutcome(array $op): array {
    // Only reads have an outcome. Stamping the chained bin's write timestamp
    // records no hits, so listing it here marked a write that succeeded as a
    // read that failed, in red, on nearly every page.
    if (!in_array($op['op'], ['get', 'getMultiple', InstrumentedBackend::CHAIN_PROBE], TRUE)) {
      return ['label' => '—', 'class' => []];
    }
    if (($op['redirects'] ?? 0) > 0) {
      return ['label' => $this->t('signpost'), 'class' => ['cache-lens-redirect']];
    }
    if ($op['hits'] > 0) {
      return ['label' => $this->t('found'), 'class' => ['cache-lens-hit']];
    }
    return ['label' => $this->t('not there'), 'class' => ['cache-lens-miss']];
  }

  /**
   * Turns an operation into a readable description.
   *
   * @param array $op
   *   The operation.
   *
   * @return mixed
   *   The label.
   */
  private function operationLabel(array $op) {
    $count = (int) $op['requested'];

    return match ($op['op']) {
      'get' => $this->t('read'),
      'getMultiple' => $this->t('read @n at once', ['@n' => $count]),
      'set' => $this->t('write'),
      'setMultiple' => $this->t('write @n', ['@n' => $count]),
      'delete' => $this->t('delete'),
      'deleteMultiple' => $this->t('delete @n', ['@n' => $count]),
      'invalidate', 'invalidateMultiple' => $this->t('mark as stale'),
      'invalidateTags' => $this->t('mark stale by label'),
      'deleteAll' => $this->t('empty this cache'),
      'invalidateAll' => $this->t('mark everything stale'),
      'garbageCollection' => $this->t('clean up'),
      'removeBin' => $this->t('remove this cache'),
      'chainProbe' => $this->t('check for recent writes'),
      'chainStamp' => $this->t('note the time of this write'),
      default => $op['op'],
    };
  }

  /**
   * Names a chained tier in the reader's terms.
   *
   * @param string $tier
   *   The tier.
   *
   * @return mixed
   *   The label.
   */
  private function tierLabel(string $tier) {
    return match ($tier) {
      'l1' => $this->t('memory'),
      'l2' => $this->t('server'),
      'chain' => $this->t('two-tier'),
      default => $tier,
    };
  }

  /**
   * Names a diagnosis level.
   *
   * @param string $level
   *   The level.
   *
   * @return mixed
   *   The label.
   */
  private function levelLabel(string $level) {
    return match ($level) {
      Diagnosis::ATTENTION => $this->t('Needs attention'),
      Diagnosis::WATCH => $this->t('Worth a look'),
      Diagnosis::CONTEXT => $this->t('Context'),
      Diagnosis::UNRELIABLE => $this->t('Unreliable'),
      default => $this->t('Healthy'),
    };
  }

  /**
   * Applies the query string filters to the sample list.
   *
   * @param array $samples
   *   The stored summaries.
   *
   * @return array
   *   The filtered summaries.
   */
  private function filterSamples(array $samples): array {
    $query = $this->requestStack->getCurrentRequest()?->query;
    if ($query === NULL) {
      return $samples;
    }

    $path = trim((string) $query->get('path', ''));
    $user = (string) $query->get('user', '');
    $minimum = (int) $query->get('min_round_trips', 0);
    // Aggregated CSS and JS are built by PHP the first time they are asked
    // for, so they are real samples — but nobody arrives here to investigate
    // an asset, and a dozen of them bury the pages that matter.
    $assets = (bool) $query->get('assets', FALSE);

    return array_values(array_filter($samples, static function (array $sample) use ($path, $user, $minimum, $assets): bool {
      if (!$assets && RouteAggregator::isAsset((string) ($sample['path'] ?? ''), (string) ($sample['route'] ?? ''))) {
        return FALSE;
      }
      if ($path !== '' && !str_contains((string) ($sample['path'] ?? ''), $path)) {
        return FALSE;
      }
      if ($user === 'auth' && empty($sample['authenticated'])) {
        return FALSE;
      }
      if ($user === 'anon' && !empty($sample['authenticated'])) {
        return FALSE;
      }
      if ($minimum > 0 && (int) ($sample['totals']['round_trips'] ?? 0) < $minimum) {
        return FALSE;
      }
      return TRUE;
    }));
  }

  /**
   * Turns a locality constant into a readable label.
   *
   * @param string $locality
   *   The locality.
   *
   * @return mixed
   *   The label.
   */
  private function localityLabel(string $locality) {
    return match ($locality) {
      'local' => $this->t('this PHP process'),
      'remote' => $this->t('a cache server'),
      'db' => $this->t('the site database'),
      'chain' => $this->t('two tiers'),
      'mixed' => $this->t('more than one place'),
      default => $this->t('not recognised'),
    };
  }

  /**
   * Shortens a fully qualified class name.
   *
   * @param string $class
   *   The class name.
   *
   * @return string
   *   The last segment.
   */
  private function shortClass(string $class): string {
    if ($class === '') {
      return '—';
    }
    $position = strrpos($class, '\\');
    return $position === FALSE ? $class : substr($class, $position + 1);
  }

}
