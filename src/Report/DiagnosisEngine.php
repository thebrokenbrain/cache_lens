<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Report;

use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Turns one analysed sample into a verdict a non-expert can act on.
 *
 * Two kinds of threshold are used, deliberately. Absolute ones answer the
 * first request on a site that has no history yet; they are conservative, so
 * they fire on things that are wrong on any site rather than on things that
 * merely look large. Relative ones compare a request against the median of
 * previous requests on the same route, which is the only way to say whether a
 * number is normal for this particular site.
 *
 * Rules are ordered and the first match wins. The order encodes what a reader
 * needs to hear first: whether the sample can be trusted at all, then whether
 * the cache is genuinely costing time, then the things worth understanding.
 */
final class DiagnosisEngine {

  use StringTranslationTrait;

  /**
   * Below this many operations there is nothing worth interpreting.
   */
  private const MINIMUM_OPERATIONS = 5;

  /**
   * Milliseconds inside the cache that are slow on any site.
   */
  private const SLOW_CACHE_MS = 100.0;

  /**
   * Milliseconds inside the cache that are slow when they also dominate.
   */
  private const NOTABLE_CACHE_MS = 40.0;

  /**
   * Share of wall time inside the cache that counts as dominating.
   */
  private const DOMINANT_SHARE = 0.35;

  /**
   * Round trips that are worth mentioning on their own.
   *
   * Raised from 250, which was chosen when the module counted a phpredis
   * transaction as a single trip and so reported roughly two and a half times
   * fewer trips than a page really makes. Left as it was, it fired on the front
   * page, on the content listing and on the status report of a stock site:
   * seven of eight ordinary pages measured were over it.
   *
   * A threshold that fires on everything says nothing, which is the same
   * reasoning already written down for the fast tier share below.
   */
  private const HEAVY_ROUND_TRIPS = 600;

  /**
   * Milliseconds one round trip costs to a cache a network hop away.
   *
   * Conservative for the deployment this module was written for, where the web
   * container and the cache are in different availability zones of the same
   * region. Used only to project what a trip count would cost there, never to
   * report what it cost here, which is measured.
   */
  private const DISTANT_TRIP_MS = 1.0;

  /**
   * Writes that indicate a request was filling the cache rather than reading.
   */
  private const FILLING_WRITES = 25;

  /**
   * Hit rate below which a request is not really reading a warm cache.
   */
  private const COLD_HIT_RATE = 40;

  /**
   * Discarded fast tier entries worth reporting on their own.
   */
  private const WASTED_L1 = 50;

  /**
   * Share of fast tier reads discarded that indicates a real problem.
   *
   * Both this and the absolute threshold must be met. A handful of discarded
   * entries is normal on any site that writes at all, and firing on it turns
   * the verdict into wallpaper: on a real run, seven of twelve samples were
   * flagged and the reader learns to ignore the colour.
   */
  private const WASTED_L1_SHARE = 0.4;

  /**
   * Tag validations reaching the database before it is worth mentioning.
   */
  private const TAG_QUERIES = 10;

  /**
   * Round trips per render lookup that indicate a redirect chain.
   */
  private const AMPLIFIED = 3.0;

  /**
   * Lookups needed before the amplification average means anything.
   */
  private const AMPLIFIED_MINIMUM_LOOKUPS = 20;

  /**
   * How much slower than the route median counts as an outlier.
   */
  private const OUTLIER_FACTOR = 2.0;

  /**
   * Produces the verdict for one sample.
   *
   * @param array $sample
   *   The analysed sample.
   * @param array|null $baseline
   *   Median figures for the same route, or NULL when there is no history.
   *
   * @return \Drupal\cache_lens\Report\Diagnosis
   *   The verdict.
   */
  public function diagnose(array $sample, ?array $baseline = NULL): Diagnosis {
    $totals = $sample['totals'] ?? [];

    // Ordered, first match wins. The order is what a reader needs to hear
    // first: whether the sample can be trusted at all, then whether the cache
    // is genuinely costing time, then the things worth understanding — and
    // within that, the ones that name something to go and fix before the ones
    // that only describe.
    //
    // "Heavy" is last of the real rules on purpose. It says a page made a lot
    // of trips and offers nothing to do about it, and while it sat above the
    // others it was displacing them: on every one of four measured pages that
    // came back "heavy", the wasted fast tier rule also matched, so the module
    // replaced "your in-process cache is warm and being thrown away, find what
    // writes to config on a normal page load" with "this page went to the
    // cache 453 times". The first is the diagnosis this module exists to make.
    //
    // Tag validation moved up for the opposite reason: it is an ATTENTION
    // level finding whose fix is one line in settings.php, and it was sitting
    // below two WATCH level rules that would swallow it.
    $verdict = $this->unreliable($sample, $totals)
      ?? $this->estimated($sample, $totals)
      ?? $this->slow($sample, $totals)
      ?? $this->tagsOnDatabase($sample, $totals)
      ?? $this->cold($totals)
      ?? $this->outlier($totals, $baseline)
      ?? $this->wastedFastTier($sample, $totals)
      ?? $this->amplified($totals)
      ?? $this->heavy($totals);

    if ($verdict !== NULL) {
      return $verdict;
    }

    return new Diagnosis(
      Diagnosis::HEALTHY,
      'healthy',
      $this->t('Nothing stands out on this request.')->render(),
      $this->t('@trips trips to the cache, @ms ms of the @wall ms this page took.', [
        '@trips' => Localised::number((int) ($totals['round_trips'] ?? 0)),
        '@ms' => Localised::number((float) ($sample['cache_ms'] ?? 0), 1),
        '@wall' => Localised::number((float) ($sample['wall_ms'] ?? 0), 1),
      ])->render(),
    );
  }

  /**
   * Flags a sample that cannot be interpreted.
   *
   * @param array $sample
   *   The analysed sample.
   * @param array $totals
   *   The sample totals.
   *
   * @return \Drupal\cache_lens\Report\Diagnosis|null
   *   The verdict, or NULL when the rule does not apply.
   */
  private function unreliable(array $sample, array $totals): ?Diagnosis {
    if (empty($sample['truncated']) && (int) ($sample['failures'] ?? 0) === 0
      && (int) ($totals['ops'] ?? 0) >= self::MINIMUM_OPERATIONS) {
      return NULL;
    }

    return new Diagnosis(
      Diagnosis::UNRELIABLE,
      'unreliable',
      $this->t('This sample is incomplete, so do not draw conclusions from it.')->render(),
      !empty($sample['truncated'])
        ? $this->t('The recorder hit its limit part way through the request, so everything after that point is missing.')->render()
        : $this->formatPlural(
          (int) ($totals['ops'] ?? 0),
          'Only one cache operation was recorded, which is too few to describe a page.',
          'Only @count cache operations were recorded, which is too few to describe a page.',
        )->render(),
      $this->t('Raise max_operations in settings.php and take another sample.')->render(),
    );
  }

  /**
   * Flags a sample whose round trip counts are guesses.
   *
   * @param array $sample
   *   The analysed sample.
   * @param array $totals
   *   The sample totals.
   *
   * @return \Drupal\cache_lens\Report\Diagnosis|null
   *   The verdict, or NULL when the rule does not apply.
   */
  private function estimated(array $sample, array $totals): ?Diagnosis {
    if (empty($totals['estimated'])) {
      return NULL;
    }

    $unknown = [];
    foreach ($sample['bins'] ?? [] as $bin) {
      if (!empty($bin['estimated'])) {
        $unknown[$bin['backend_class']] = TRUE;
      }
    }

    return new Diagnosis(
      Diagnosis::UNRELIABLE,
      'estimated',
      $this->t('Some of these numbers are estimates.')->render(),
      $this->t('Cache Lens does not recognise @classes, so it cannot know whether that backend groups several keys into one request. It assumed the worst case: one trip per key. The real figure may be much lower.', [
        '@classes' => implode(', ', array_keys($unknown)),
      ])->render(),
      $this->t('Everything except the trip counts is still accurate.')->render(),
    );
  }

  /**
   * Flags a request that genuinely spent its time waiting on the cache.
   *
   * @param array $sample
   *   The analysed sample.
   * @param array $totals
   *   The sample totals.
   *
   * @return \Drupal\cache_lens\Report\Diagnosis|null
   *   The verdict, or NULL when the rule does not apply.
   */
  private function slow(array $sample, array $totals): ?Diagnosis {
    $cache = (float) ($sample['cache_ms'] ?? 0);
    $wall = (float) ($sample['wall_ms'] ?? 0);
    $share = $wall > 0 ? $cache / $wall : 0.0;

    if ($cache < self::SLOW_CACHE_MS && !($cache >= self::NOTABLE_CACHE_MS && $share >= self::DOMINANT_SHARE)) {
      return NULL;
    }

    // The bin that cost the most time, not the one that made the most trips.
    // This verdict's headline is in milliseconds, so pointing at the busiest
    // bin sent the reader to a row that was not the expensive one — and the
    // table it names is now sorted by time as well.
    $bins = $sample['bins'] ?? [];
    $topBin = '';
    $worst = -1.0;
    foreach ($bins as $bin) {
      if ((float) ($bin['ms'] ?? 0) > $worst) {
        $worst = (float) ($bin['ms'] ?? 0);
        $topBin = (string) ($bin['bin'] ?? '');
      }
    }

    return new Diagnosis(
      Diagnosis::ATTENTION,
      'slow',
      $this->t('The cache itself cost @ms ms of this page.', ['@ms' => Localised::number($cache, 1)])->render(),
      $wall > 0
        ? $this->t('That is @percent% of the @wall ms the page took, spread over @trips trips.', [
          '@percent' => (int) round($share * 100),
          '@wall' => Localised::number($wall, 1),
          '@trips' => Localised::number((int) ($totals['round_trips'] ?? 0)),
        ])->render()
        : '',
      $topBin !== ''
        ? $this->t('Start with the "@bin" row in the table below: it is the most expensive.', ['@bin' => $topBin])->render()
        : '',
    );
  }

  /**
   * Explains a request that was filling the cache rather than reading it.
   *
   * @param array $totals
   *   The sample totals.
   *
   * @return \Drupal\cache_lens\Report\Diagnosis|null
   *   The verdict, or NULL when the rule does not apply.
   */
  private function cold(array $totals): ?Diagnosis {
    $hitRate = $totals['hit_rate'] ?? NULL;
    if ((int) ($totals['writes'] ?? 0) < self::FILLING_WRITES) {
      return NULL;
    }
    if ($hitRate !== NULL && $hitRate >= self::COLD_HIT_RATE) {
      return NULL;
    }

    return new Diagnosis(
      Diagnosis::CONTEXT,
      'cold',
      $this->t('This request was filling the cache, not reading it.')->render(),
      $this->t('@writes entries written, @hit% of reads found data, @trips trips. That is normal right after a deployment or a cache rebuild.', [
        '@writes' => Localised::number((int) $totals['writes']),
        '@hit' => $hitRate ?? 0,
        '@trips' => Localised::number((int) ($totals['round_trips'] ?? 0)),
      ])->render(),
      $this->t('Load the same page again and compare. The second visit is the one that describes your site.')->render(),
    );
  }

  /**
   * Flags a request that is far slower than its own route usually is.
   *
   * @param array $totals
   *   The sample totals.
   * @param array|null $baseline
   *   Median figures for the same page, or NULL when there is no history.
   *
   * @return \Drupal\cache_lens\Report\Diagnosis|null
   *   The verdict, or NULL when the rule does not apply.
   */
  private function outlier(array $totals, ?array $baseline): ?Diagnosis {
    if ($baseline === NULL || ($baseline['samples'] ?? 0) < 3) {
      return NULL;
    }

    $median = (float) ($baseline['round_trips'] ?? 0);
    $trips = (int) ($totals['round_trips'] ?? 0);
    if ($median <= 0 || $trips < $median * self::OUTLIER_FACTOR) {
      return NULL;
    }

    return new Diagnosis(
      Diagnosis::WATCH,
      'outlier',
      $this->t('This request did far more cache work than this page usually does.')->render(),
      $this->t('@trips trips against a median of @median across @n samples of this page.', [
        '@trips' => Localised::number($trips),
        '@median' => Localised::number((int) $median),
        '@n' => $baseline['samples'],
      ])->render(),
      $this->t('Something was cold or had just been invalidated. Compare it with a typical sample of the same page.')->render(),
    );
  }

  /**
   * Flags a request that makes an unusual number of trips.
   *
   * @param array $totals
   *   The sample totals.
   *
   * @return \Drupal\cache_lens\Report\Diagnosis|null
   *   The verdict, or NULL when the rule does not apply.
   */
  private function heavy(array $totals): ?Diagnosis {
    $trips = (int) ($totals['round_trips'] ?? 0);
    if ($trips < self::HEAVY_ROUND_TRIPS) {
      return NULL;
    }

    $remote = (int) ($totals['remote'] ?? 0);
    $db = (int) ($totals['db'] ?? 0);
    $networkMs = (float) ($totals['network_ms'] ?? 0.0);

    // Trips to the database are trips. On a stock Drupal every bin is a
    // database bin, so "remote" is zero and this branch used to announce that
    // hundreds of SQL queries "never left this machine, so they are cheap" —
    // false anywhere, and false in the exact deployment the module exists for,
    // where the database is in another availability zone. The two are named
    // separately because the fix for each is different, and the total is what
    // the reader was shown in the headline.
    $away = $remote + $db;

    // What each trip cost here is measured, so it is what gets reported. An
    // earlier version multiplied the trip count by a textbook per-trip latency
    // instead, and on a cache sitting beside the web server it produced a
    // sentence claiming hundreds of milliseconds of waiting directly above the
    // measured figure of twenty-six. Two numbers that cannot both be true is
    // the fastest way to lose a reader.
    $detail = match (TRUE) {
      $remote > 0 && $db > 0 => $this->t('@remote went to the cache server and @db to the database. Together they cost @ms ms, about @each ms each.', [
        '@remote' => Localised::number($remote),
        '@db' => Localised::number($db),
        '@ms' => Localised::number($networkMs, 1),
        '@each' => Localised::number($networkMs / max(1, $away), 2),
      ])->render(),
      $db > 0 => $this->t('All @db of them were queries to the database, which is where this site keeps its cache. They cost @ms ms, about @each ms each.', [
        '@db' => Localised::number($db),
        '@ms' => Localised::number($networkMs, 1),
        '@each' => Localised::number($networkMs / max(1, $db), 2),
      ])->render(),
      $remote > 0 => $this->t('@remote of those left this machine and cost @ms ms in total, about @each ms each.', [
        '@remote' => Localised::number($remote),
        '@ms' => Localised::number($networkMs, 1),
        '@each' => Localised::number($networkMs / $remote, 2),
      ])->render(),
      default => $this->t('None of them left this machine, so they are cheap — but they are still work.')->render(),
    };

    // The projection is the point of the count. Trips are paid one after
    // another, so their cost scales with the distance to whatever answers
    // them, and a number that is harmless beside the web server is not
    // harmless across an availability zone. That applies to the database
    // exactly as it applies to the cache server. One millisecond per trip is
    // the conservative figure for that hop, and it is named rather than hidden
    // inside the arithmetic.
    if ($away > 0 && $networkMs / $away < self::DISTANT_TRIP_MS) {
      $detail .= ' ' . $this->t('They are nearly free here because the cache is close. The same page against a cache one network hop away, where a trip costs about a millisecond, would wait roughly @projected ms instead.', [
        '@projected' => Localised::number((int) round($away * self::DISTANT_TRIP_MS)),
      ])->render();
    }

    return new Diagnosis(
      Diagnosis::WATCH,
      'heavy',
      $this->t('This page went out to the cache @trips times.', ['@trips' => Localised::number($trips)])->render(),
      $detail,
      $this->t('The bin at the top of the table below is where to look first.')->render(),
    );
  }

  /**
   * Flags a fast tier that is warm and being thrown away.
   *
   * @param array $sample
   *   The analysed sample.
   * @param array $totals
   *   The sample totals.
   *
   * @return \Drupal\cache_lens\Report\Diagnosis|null
   *   The verdict, or NULL when the rule does not apply.
   */
  private function wastedFastTier(array $sample, array $totals): ?Diagnosis {
    $stale = (int) ($totals['l1_stale'] ?? 0);
    // l1_hits is everything the fast tier still held, discarded entries
    // included, so it is already the denominator. Adding the discarded ones to
    // it counted them twice and quietly raised the share this rule demands
    // from the declared 40% to 67%, which is a false negative in the very
    // diagnosis that points at the problem this module was written for.
    $looked = (int) ($totals['l1_hits'] ?? 0);

    if ($stale < self::WASTED_L1 || $looked < 20 || $stale < $looked * self::WASTED_L1_SHARE) {
      return NULL;
    }

    $bins = [];
    foreach ($sample['bins'] ?? [] as $bin) {
      if (($bin['l1_stale'] ?? 0) > 0) {
        $bins[] = $bin['bin'];
      }
    }

    return new Diagnosis(
      Diagnosis::WATCH,
      'wasted_fast_tier',
      $this->t('The in-process cache is warm but is being thrown away.')->render(),
      $this->t("@n entries were found in this server's own memory and discarded because something had written to the same cache. Affected: @bins.", [
        '@n' => Localised::number($stale),
        '@bins' => implode(', ', $bins) ?: $this->t('none named'),
      ])->render(),
      $this->t("A single write makes every server's memory copy untrustworthy. Find what writes to those caches on a normal page load.")->render(),
    );
  }

  /**
   * Flags cache tag validation going to the database.
   *
   * @param array $sample
   *   The analysed sample.
   * @param array $totals
   *   The sample totals.
   *
   * @return \Drupal\cache_lens\Report\Diagnosis|null
   *   The verdict, or NULL when the rule does not apply.
   */
  private function tagsOnDatabase(array $sample, array $totals): ?Diagnosis {
    $checksums = $sample['checksums'] ?? [];
    $queries = (int) ($checksums['queries'] ?? 0);
    $provider = (string) ($checksums['provider'] ?? '');

    if ($queries < self::TAG_QUERIES || (int) ($totals['remote'] ?? 0) === 0) {
      return NULL;
    }
    if (!str_contains($provider, 'DatabaseCacheTagsChecksum')) {
      return NULL;
    }

    return new Diagnosis(
      Diagnosis::ATTENTION,
      'tags_on_database',
      $this->t('Cache validity checks went to the database @n times.', ['@n' => Localised::number($queries)])->render(),
      $this->t('Your cache lives on a remote server but the record of what is still valid lives in the database, so every check is a database query hidden inside a cache read. This one is a single line in settings.php.')->render(),
      $this->t('See the configuration audit for the exact line.')->render(),
      'cache_lens.audit',
    );
  }

  /**
   * Flags render lookups that cost several trips each.
   *
   * @param array $totals
   *   The sample totals.
   *
   * @return \Drupal\cache_lens\Report\Diagnosis|null
   *   The verdict, or NULL when the rule does not apply.
   */
  private function amplified(array $totals): ?Diagnosis {
    $amplification = $totals['amplification'] ?? NULL;
    if ($amplification === NULL
      || $amplification < self::AMPLIFIED
      || (int) ($totals['backed_lookups'] ?? 0) < self::AMPLIFIED_MINIMUM_LOOKUPS) {
      return NULL;
    }

    return new Diagnosis(
      Diagnosis::WATCH,
      'amplified',
      // Worded for its denominator. This average is over the lookups that
      // actually reached a backend, while the table below divides by every
      // lookup of a fragment, so a headline saying "each fragment" sent the
      // reader to a table where no row matched the number.
      $this->t('Each fragment that had to be fetched took @n trips to find.', ['@n' => Localised::number((float) $amplification, 1)])->render(),
      $this->t('Drupal stores signposts pointing at the real entry when a fragment varies by things like language or permissions. Following them costs one extra trip each, and they cannot be done in parallel. Averaged over the @n lookups that reached a cache; the ones answered from memory make no trip at all and are left out.', [
        '@n' => Localised::number((int) ($totals['backed_lookups'] ?? 0)),
      ])->render(),
      $this->t('See "Page fragments looked up" below for which fragments, and what they vary by. Its "Trips each" column divides by every lookup of a fragment, so an individual row can read lower than this average.')->render(),
    );
  }

}
