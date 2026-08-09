<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Report;

/**
 * Groups samples so a reader is never asked to conclude anything from one.
 *
 * A single request is dominated by noise. Real measurements on an idle laptop
 * showed a page doing half the cache work of the previous one and still taking
 * longer, because the machine was busy elsewhere. Anyone shown only the second
 * row would draw a confident and wrong conclusion.
 *
 * Medians rather than means throughout: one cold request after a deployment
 * would drag an average far enough to hide everything else.
 */
final class RouteAggregator {

  /**
   * Samples needed before a group is worth summarising.
   */
  public const MINIMUM_SAMPLES = 3;

  /**
   * How many stored samples any consumer looks at by default.
   *
   * Shared so the screen, the export and the baseline of a single request all
   * describe the same window. When they disagree, the same page shows two
   * different medians depending on where you read it.
   */
  public const DEFAULT_WINDOW = 200;

  /**
   * Drops the samples that describe an asset rather than a page.
   *
   * Aggregated CSS and JS are built by PHP the first time they are requested,
   * so they are real measurements — but nobody investigates an asset, and a
   * dozen of them bury the pages. The interface hides them, and the export has
   * to hide them too or the two disagree about what the medians mean.
   *
   * @param array $summaries
   *   Stored summaries.
   *
   * @return array
   *   The summaries that describe pages.
   */
  public function pagesOnly(array $summaries): array {
    return array_values(array_filter(
      $summaries,
      static fn (array $s): bool => !self::isAsset((string) ($s['path'] ?? ''), (string) ($s['route'] ?? '')),
    ));
  }

  /**
   * Decides whether a sample is an asset rather than a page.
   *
   * @param string $path
   *   The request path.
   * @param string $route
   *   The route name.
   *
   * @return bool
   *   TRUE when the sample is an aggregated asset or a favicon.
   */
  public static function isAsset(string $path, string $route): bool {
    if ($route === 'system.css_asset' || $route === 'system.js_asset') {
      return TRUE;
    }
    return str_contains($path, '/files/css/')
      || str_contains($path, '/files/js/')
      || str_ends_with($path, '.ico');
  }

  /**
   * Groups summaries by route.
   *
   * @param array $summaries
   *   Stored sample summaries.
   *
   * @return array
   *   One entry per route, busiest first.
   */
  public function byRoute(array $summaries): array {
    $groups = [];

    foreach ($summaries as $summary) {
      $key = ($summary['route'] ?? '') !== '' ? $summary['route'] : ($summary['path'] ?? '/');
      $groups[$key] ??= [
        'route' => $summary['route'] ?? '',
        'path' => $summary['path'] ?? '',
        'samples' => 0,
        'authenticated' => 0,
        'round_trips' => [],
        'remote' => [],
        'cache_ms' => [],
        'wall_ms' => [],
        'hit_rate' => [],
        'worst_id' => '',
        'worst_trips' => -1,
        'slowest_id' => '',
        'slowest_ms' => -1.0,
      ];

      $group = &$groups[$key];
      $totals = $summary['totals'] ?? [];
      $trips = (int) ($totals['round_trips'] ?? 0);

      $group['samples']++;
      $group['authenticated'] += !empty($summary['authenticated']) ? 1 : 0;
      $group['round_trips'][] = $trips;
      $group['remote'][] = (int) ($totals['remote'] ?? 0);
      $group['cache_ms'][] = (float) ($summary['cache_ms'] ?? 0);
      $group['wall_ms'][] = (float) ($summary['wall_ms'] ?? 0);
      if (($totals['hit_rate'] ?? NULL) !== NULL) {
        $group['hit_rate'][] = (int) $totals['hit_rate'];
      }
      if ($trips > $group['worst_trips']) {
        $group['worst_trips'] = $trips;
        $group['worst_id'] = (string) ($summary['id'] ?? '');
      }

      // Tracked apart from the busiest one. They are usually not the same
      // sample, and a link labelled "slowest" that opened the one with the
      // most round trips was answering a question nobody had asked.
      $cacheMs = (float) ($summary['cache_ms'] ?? 0);
      if ($cacheMs > $group['slowest_ms']) {
        $group['slowest_ms'] = $cacheMs;
        $group['slowest_id'] = (string) ($summary['id'] ?? '');
      }
      unset($group);
    }

    foreach ($groups as $key => $group) {
      $groups[$key] = $this->finalise($group);
    }

    uasort($groups, static fn (array $a, array $b): int => $b['median_round_trips'] <=> $a['median_round_trips']);

    return array_values($groups);
  }

  /**
   * Returns the baseline for one route, when there is enough history.
   *
   * @param array $summaries
   *   Stored sample summaries.
   * @param string $route
   *   The route name.
   * @param string $path
   *   The path, used when the route name is empty.
   *
   * @return array|null
   *   The baseline, or NULL when there are too few samples to be meaningful.
   */
  public function baselineFor(array $summaries, string $route, string $path = ''): ?array {
    $key = $route !== '' ? $route : $path;

    foreach ($this->byRoute($summaries) as $group) {
      $groupKey = $group['route'] !== '' ? $group['route'] : $group['path'];
      if ($groupKey !== $key) {
        continue;
      }
      return $group['samples'] >= self::MINIMUM_SAMPLES
        ? [
          'samples' => $group['samples'],
          'round_trips' => $group['median_round_trips'],
          'cache_ms' => $group['median_cache_ms'],
          'wall_ms' => $group['median_wall_ms'],
        ]
        : NULL;
    }

    return NULL;
  }

  /**
   * Summarises every sample, regardless of route.
   *
   * @param array $summaries
   *   Stored sample summaries.
   *
   * @return array
   *   Overall medians, or an empty array when there is nothing stored.
   */
  public function overall(array $summaries): array {
    if ($summaries === []) {
      return [];
    }

    $trips = $cache = $wall = [];
    foreach ($summaries as $summary) {
      $trips[] = (int) ($summary['totals']['round_trips'] ?? 0);
      $cache[] = (float) ($summary['cache_ms'] ?? 0);
      $wall[] = (float) ($summary['wall_ms'] ?? 0);
    }

    return [
      'samples' => count($summaries),
      'routes' => count($this->byRoute($summaries)),
      'median_round_trips' => (int) self::median($trips),
      'median_cache_ms' => round(self::median($cache), 1),
      'median_wall_ms' => round(self::median($wall), 1),
    ];
  }

  /**
   * Replaces the collected series of one group with their medians.
   *
   * @param array $group
   *   The accumulated group.
   *
   * @return array
   *   The group, ready for display.
   */
  private function finalise(array $group): array {
    return [
      'route' => $group['route'],
      'path' => $group['path'],
      'samples' => $group['samples'],
      'authenticated' => $group['authenticated'],
      'median_round_trips' => (int) self::median($group['round_trips']),
      'worst_round_trips' => max($group['round_trips']),
      'median_remote' => (int) self::median($group['remote']),
      'median_cache_ms' => round(self::median($group['cache_ms']), 1),
      'median_wall_ms' => round(self::median($group['wall_ms']), 1),
      'median_hit_rate' => $group['hit_rate'] === [] ? NULL : (int) self::median($group['hit_rate']),
      'worst_id' => $group['worst_id'],
      'slowest_id' => $group['slowest_id'],
      'slowest_cache_ms' => round(max(0.0, $group['slowest_ms']), 1),
    ];
  }

  /**
   * Computes the median of a series.
   *
   * @param array $values
   *   Numeric values.
   *
   * @return float
   *   The median, or zero for an empty series.
   */
  private static function median(array $values): float {
    if ($values === []) {
      return 0.0;
    }

    sort($values);
    $count = count($values);
    $middle = intdiv($count, 2);

    return $count % 2 === 1
      ? (float) $values[$middle]
      : ((float) $values[$middle - 1] + (float) $values[$middle]) / 2;
  }

}
