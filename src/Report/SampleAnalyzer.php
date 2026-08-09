<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Report;

use Drupal\cache_lens\Cache\BackendProfile;
use Drupal\cache_lens\Cache\InstrumentedBackend;
use Drupal\cache_lens\Recorder\Recorder;

/**
 * Turns a raw request buffer into the numbers the report is built from.
 *
 * All of this runs after the response has been sent, so it can afford to be
 * readable rather than frugal. The recorder is the part that had to be cheap.
 *
 * Two rules govern the arithmetic here. Within one row every figure is counted
 * in the same unit: a chained bin reports what the caller asked for and got,
 * never the sum of what its two tiers happened to see. And no figure is
 * derived twice, because a chained backend's own timing already contains the
 * timing of the tiers underneath it.
 */
final class SampleAnalyzer {

  /**
   * How many individual operations are kept for the detail view.
   */
  private const MAX_OPERATIONS_KEPT = 1500;

  /**
   * Operations that read data.
   */
  private const READ_OPS = ['get' => TRUE, 'getMultiple' => TRUE];

  /**
   * Constructs a SampleAnalyzer.
   *
   * @param \Drupal\cache_lens\Report\CidRedactor $redactor
   *   Removes request data from cache IDs before they are stored.
   */
  public function __construct(private readonly CidRedactor $redactor) {}

  /**
   * Builds the analysed sample.
   *
   * @param array $raw
   *   The recorder buffer, as returned by drain().
   * @param array $context
   *   Request metadata.
   *
   * @return array
   *   The analysed sample, ready to store and render.
   */
  public function analyze(array $raw, array $context): array {
    $ops = $raw['ops'] ?? [];
    $lookups = $raw['lookups'] ?? [];
    $backends = $this->indexBackends($raw['backends'] ?? []);

    $bins = [];
    foreach ($ops as $op) {
      $bin = $op[Recorder::OP_BIN];
      $bins[$bin] ??= ['bin' => $bin, 'lookups' => 0, 'localities' => []] + $this->emptyCounters();
      $this->accumulate($bins[$bin], $op);
    }

    foreach ($bins as $bin => $data) {
      $bins[$bin] = $this->finaliseBin($data, $backends);
    }

    $analysedLookups = $this->analyzeLookups($lookups, $ops, $bins);

    $totals = $this->totalsFromBins($bins, $lookups, $analysedLookups);

    uasort($bins, static fn (array $a, array $b): int => $b['round_trips'] <=> $a['round_trips'] ?: $b['ms'] <=> $a['ms']);

    $checksums = $raw['checksums'] ?? [];
    $wallMs = (float) ($context['wall_ms'] ?? 0.0);
    $cacheMs = $totals['ms'];

    return [
      'id' => $context['id'] ?? '',
      'time' => $context['time'] ?? 0.0,
      // Redacted like a cache ID, and for the same reason: core builds one-time
      // login links whose credential lives in the path, and a stored sample
      // would otherwise put a working one on the report.
      'path' => $this->redactor->redactPath(
        (string) ($context['path'] ?? ''),
        (string) ($context['route'] ?? ''),
      ),
      'route' => $context['route'] ?? '',
      'method' => $context['method'] ?? 'GET',
      'status' => $context['status'] ?? 0,
      'uid' => $context['uid'] ?? 0,
      'authenticated' => (bool) ($context['authenticated'] ?? FALSE),
      'core_version' => $context['core_version'] ?? '',
      'core_major' => (int) ($context['core_major'] ?? 0),
      'wall_ms' => round($wallMs, 1),
      'cache_ms' => $cacheMs,
      'network_ms' => $totals['network_ms'],
      'local_ms' => $totals['local_ms'],
      'cpu_ms' => $context['cpu_ms'] ?? NULL,
      'unaccounted_ms' => $wallMs > 0 ? round(max(0.0, $wallMs - $cacheMs), 1) : NULL,
      'totals' => $totals,
      'bins' => array_values($bins),
      'lookups' => $analysedLookups['lookups'],
      'hot_lookups' => $analysedLookups['hot'],
      'contexts' => $analysedLookups['contexts'],
      'checksums' => [
        'count' => (int) ($checksums['count'] ?? 0),
        'tags' => (int) ($checksums['tags'] ?? 0),
        'queries' => (int) ($checksums['queries'] ?? 0),
        'ms' => self::toMs((int) ($checksums['duration'] ?? 0)),
        'provider' => $context['checksum_provider'] ?? '',
      ],
      'operations' => $this->summariseOperations($ops),
      'verification' => $this->verify($raw['verification'] ?? NULL, $totals),
      'truncated' => (bool) ($raw['truncated'] ?? FALSE),
      'failures' => (int) ($raw['failures'] ?? 0),
      'notes' => [],
    ];
  }

  /**
   * Compares what the module counted against what the server reported.
   *
   * The module derives round trips from the operation and the backend; the
   * server counts commands it actually executed. They are not the same unit —
   * a pipelined read is several commands in one trip — so the comparison is a
   * sanity check rather than an equality. What it catches is the case that
   * matters: traffic the module never saw at all.
   *
   * @param array|null $reading
   *   The probe reading, when one was taken.
   * @param array $totals
   *   The request totals.
   *
   * @return array|null
   *   The verification, or NULL when nothing could be verified.
   */
  private function verify(?array $reading, array $totals): ?array {
    if ($reading === NULL) {
      return NULL;
    }

    $counted = (int) ($totals['remote'] ?? 0);
    $reported = (int) $reading['commands'];

    return [
      'server' => $reading['server'],
      'commands' => $reported,
      'counted' => $counted,
      // Commands can only exceed trips, never fall short, because a trip
      // carries at least one command. Fewer means the reading was polluted or
      // the connection is shared.
      'unexplained' => max(0, $reported - $counted),
      'isolated' => (bool) $reading['isolated'],
      'clients' => (int) $reading['clients'],
      'by_command' => array_slice($reading['by_command'], 0, 12, TRUE),
      // The other half of what the cache costs. Round trips say how often the
      // page waited; these say how much each wait carried. Payload compression
      // moves these and leaves the trip count untouched, so without them there
      // is no way to tell whether compressing was worth it.
      'bytes_in' => (int) ($reading['bytes_in'] ?? 0),
      'bytes_out' => (int) ($reading['bytes_out'] ?? 0),
    ];
  }

  /**
   * Indexes the registered backends by bin and tier.
   *
   * @param array $backends
   *   The backends the recorder collected.
   *
   * @return array
   *   Backend descriptions keyed by "bin/tier".
   */
  private function indexBackends(array $backends): array {
    $indexed = [];
    foreach ($backends as $backend) {
      $indexed[$backend['bin'] . '/' . $backend['tier']] = $backend;
    }
    return $indexed;
  }

  /**
   * Returns a zeroed counter set.
   *
   * @return array
   *   The counters used for a bin.
   */
  private function emptyCounters(): array {
    return [
      'ops' => 0,
      'reads' => 0,
      'hits' => 0,
      'redirects' => 0,
      'writes' => 0,
      'round_trips' => 0,
      'remote' => 0,
      'db' => 0,
      'local' => 0,
      'l1_hits' => 0,
      'l2_hits' => 0,
      'l1_reads' => 0,
      'chain_ops' => 0,
      'chain_reads' => 0,
      'chain_hits' => 0,
      'chain_writes' => 0,
      'chain_redirects' => 0,
      'probes' => 0,
      'stamps' => 0,
      'l1_stale' => 0,
      'ns' => 0,
      'network_ns' => 0,
      'local_ns' => 0,
    ];
  }

  /**
   * Folds one operation into a bin's counters.
   *
   * @param array $counters
   *   The counters to update, by reference.
   * @param array $op
   *   The recorded operation.
   */
  private function accumulate(array &$counters, array $op): void {
    $name = $op[Recorder::OP_NAME];
    $tier = $op[Recorder::OP_TIER];
    $locality = $op[Recorder::OP_LOCALITY];
    $requested = $op[Recorder::OP_REQUESTED];
    $hits = $op[Recorder::OP_HITS];
    $roundTrips = $op[Recorder::OP_ROUND_TRIPS];
    $duration = $op[Recorder::OP_DURATION];

    $counters['ops']++;
    $counters['round_trips'] += $roundTrips;

    // A chained backend's own duration already contains the time of the two
    // tiers underneath it, so only the tiers contribute to any time figure.
    if ($locality !== BackendProfile::CHAIN) {
      $counters['ns'] += $duration;
      $counters['localities'][$locality] = TRUE;
      if ($locality === BackendProfile::LOCAL) {
        $counters['local_ns'] += $duration;
      }
      else {
        $counters['network_ns'] += $duration;
      }
    }

    match ($locality) {
      BackendProfile::REMOTE, BackendProfile::UNKNOWN => $counters['remote'] += $roundTrips,
      BackendProfile::DATABASE => $counters['db'] += $roundTrips,
      BackendProfile::CHAIN => NULL,
      default => $counters['local']++,
    };

    // The chained backend's own timestamp traffic is a real round trip,
    // counted above, but it is neither a read nor a write of site data and
    // must stay out of every figure describing what the page asked the cache
    // for. Reading the stamp and writing it are counted separately: they cost
    // the same but they mean opposite things to a reader.
    if ($name === InstrumentedBackend::CHAIN_PROBE) {
      $counters['probes']++;
      return;
    }
    if ($name === InstrumentedBackend::CHAIN_STAMP) {
      $counters['stamps']++;
      return;
    }

    if (isset(self::READ_OPS[$name])) {
      if ($tier === 'chain') {
        $counters['chain_ops']++;
        $counters['chain_reads'] += $requested;
        $counters['chain_hits'] += $hits;
        $counters['chain_redirects'] += $op[Recorder::OP_REDIRECTS];
      }
      else {
        $counters['reads'] += $requested;
        $counters['hits'] += $hits;
        $counters['redirects'] += $op[Recorder::OP_REDIRECTS];
      }

      if ($tier === 'l1') {
        $counters['l1_reads']++;
        $counters['l1_hits'] += $hits;
      }
      elseif ($tier === 'l2') {
        $counters['l2_hits'] += $hits;
      }
      return;
    }

    if (str_starts_with($name, 'set')) {
      if ($tier === 'chain') {
        $counters['chain_ops']++;
        $counters['chain_writes'] += $requested;
      }
      else {
        $counters['writes'] += $requested;
      }
    }
  }

  /**
   * Completes the derived figures of one bin.
   *
   * @param array $data
   *   The accumulated bin counters.
   * @param array $backends
   *   The registered backends, keyed by "bin/tier".
   *
   * @return array
   *   The bin, ready for display.
   */
  private function finaliseBin(array $data, array $backends): array {
    $bin = $data['bin'];
    $chained = $data['chain_ops'] > 0;

    if ($chained) {
      // Every figure describing what the page asked for comes from the chain
      // wrapper, which is the only place that knows what the caller received.
      // Mixing in the tiers would count one logical read two or three times.
      $data['reads'] = $data['chain_reads'];
      $data['hits'] = $data['chain_hits'];
      $data['writes'] = $data['chain_writes'];
      $data['redirects'] = $data['chain_redirects'];

      // Whatever the chain handed back that the consistent tier did not supply
      // must have come from the fast tier and survived; anything else the fast
      // tier returned was discarded as older than the last write.
      $survived = max(0, $data['chain_hits'] - $data['l2_hits']);
      $data['l1_stale'] = max(0, $data['l1_hits'] - $survived);
    }

    $backend = $backends[$bin . '/' . ($chained ? 'l2' : '')] ?? $backends[$bin . '/chain'] ?? NULL;

    $data['chained'] = $chained;
    $data['network_ms'] = self::toMs($data['network_ns']);
    $data['local_ms'] = self::toMs($data['local_ns']);
    // Composed from the two parts shown beside it rather than rounded on its
    // own. Rounding all three separately left rows whose own halves did not
    // add up to their total, out by a tenth of a millisecond, which reads as
    // an error in a report whose whole claim is that its figures agree.
    $data['ms'] = round($data['network_ms'] + $data['local_ms'], 1);
    $data['hit_rate'] = self::rate($data['hits'] - $data['redirects'], $data['reads'] - $data['redirects']);
    $data['locality'] = self::describeLocality(array_keys($data['localities']));
    $data['backend'] = $backend['label'] ?? '';
    $data['backend_class'] = $backend['class'] ?? '';
    $data['estimated'] = (bool) ($backend['estimated'] ?? FALSE);

    if ($chained) {
      $l1 = $backends[$bin . '/l1'] ?? NULL;
      $data['tiers'] = [
        'l1' => $l1['label'] ?? '',
        'l2' => $backend['label'] ?? '',
      ];
    }

    unset($data['localities']);

    return $data;
  }

  /**
   * Builds the request totals from the finalised bins.
   *
   * @param array $bins
   *   The finalised bins.
   * @param array $lookups
   *   The raw lookups.
   * @param array $analysedLookups
   *   The analysed lookups.
   *
   * @return array
   *   The totals, guaranteed to agree with the bin table.
   */
  private function totalsFromBins(array $bins, array $lookups, array $analysedLookups): array {
    $totals = [
      'ops' => 0,
      'reads' => 0,
      'hits' => 0,
      'redirects' => 0,
      'writes' => 0,
      'round_trips' => 0,
      'remote' => 0,
      'db' => 0,
      'local' => 0,
      'l1_hits' => 0,
      'l2_hits' => 0,
      'l1_stale' => 0,
      'probes' => 0,
      'stamps' => 0,
      'ns' => 0,
      'network_ns' => 0,
      'local_ns' => 0,
    ];

    $estimated = FALSE;
    foreach ($bins as $bin) {
      foreach (array_keys($totals) as $key) {
        $totals[$key] += $bin[$key];
      }
      $estimated = $estimated || $bin['estimated'];
    }

    $totals['network_ms'] = self::toMs($totals['network_ns']);
    $totals['local_ms'] = self::toMs($totals['local_ns']);
    // Same reasoning as per bin: the headline is the sum of the two figures
    // printed underneath it, so "waiting on the network" plus "reading caches
    // in this process" always equals "time in cache" exactly.
    $totals['ms'] = round($totals['network_ms'] + $totals['local_ms'], 1);
    $totals['hit_rate'] = self::rate($totals['hits'] - $totals['redirects'], $totals['reads'] - $totals['redirects']);
    $totals['estimated'] = $estimated;
    $totals['lookups'] = count($lookups);
    $totals['backed_lookups'] = $analysedLookups['backed_lookups'];
    $totals['free_lookups'] = $analysedLookups['free_lookups'];
    $totals['amplification'] = $analysedLookups['amplification'];
    unset($totals['ns'], $totals['network_ns'], $totals['local_ns']);

    return $totals;
  }

  /**
   * Attributes backend operations to the logical lookups that caused them.
   *
   * @param array $lookups
   *   The recorded lookups.
   * @param array $ops
   *   The recorded operations.
   * @param array $bins
   *   The per bin aggregates, updated in place with a lookup count.
   *
   * @return array
   *   The analysed lookups, the repeat offenders and the context tally.
   */
  private function analyzeLookups(array $lookups, array $ops, array &$bins): array {
    $empty = [
      'lookups' => [],
      'hot' => [],
      'contexts' => [],
      'amplification' => NULL,
      'backed_lookups' => 0,
      'free_lookups' => 0,
    ];
    if ($lookups === []) {
      return $empty;
    }

    $perLookup = [];
    foreach ($ops as $op) {
      $index = $op[Recorder::OP_LOOKUP];
      if ($index < 0 || $op[Recorder::OP_TIER] === 'chain') {
        continue;
      }

      // A lookup only owns the traffic of its own bin. Anything else that
      // happened while it was open belongs to whatever triggered it, and
      // charging it here would make an innocent element look expensive.
      $sameBin = isset($lookups[$index]) && $lookups[$index][Recorder::LOOKUP_BIN] === $op[Recorder::OP_BIN];
      if (!$sameBin) {
        continue;
      }

      $perLookup[$index] ??= ['read_trips' => 0, 'write_trips' => 0, 'reads' => 0, 'writes' => 0, 'redirects' => 0];
      $name = $op[Recorder::OP_NAME];

      if (isset(self::READ_OPS[$name])) {
        $perLookup[$index]['read_trips'] += $op[Recorder::OP_ROUND_TRIPS];
        $perLookup[$index]['reads']++;
        $perLookup[$index]['redirects'] += $op[Recorder::OP_REDIRECTS];
      }
      elseif (str_starts_with($name, 'set')) {
        $perLookup[$index]['write_trips'] += $op[Recorder::OP_ROUND_TRIPS];
        $perLookup[$index]['writes']++;
      }
    }

    // A batch is one call to the backend answering several lookups, so the
    // recorder can only attribute its operations to whichever member happened
    // to be innermost. Spreading them over the members is what makes the
    // fragment table add up and stops amplification dividing a batch's trips
    // by one when it answered a dozen questions.
    $perLookup = $this->spreadBatches($perLookup, $lookups);

    $analysed = [];
    $byKeys = [];
    $contexts = [];
    $readTrips = 0;
    $backed = 0;

    foreach ($lookups as $index => $lookup) {
      $attributed = $perLookup[$index] ?? [
        'read_trips' => 0,
        'write_trips' => 0,
        'reads' => 0,
        'writes' => 0,
        'redirects' => 0,
      ];
      $bin = $lookup[Recorder::LOOKUP_BIN];
      $keys = $this->redactor->redact($lookup[Recorder::LOOKUP_KEYS]);
      $trips = $attributed['read_trips'] + $attributed['write_trips'];

      // Amplification describes the read path: how many trips it took to
      // answer one question. Writes are a different story and are reported
      // separately rather than blended in.
      $readTrips += $attributed['read_trips'];
      if ($attributed['read_trips'] > 0) {
        $backed++;
      }

      $entry = [
        'bin' => $bin,
        'keys' => $keys,
        'op' => $lookup[Recorder::LOOKUP_OP],
        'contexts' => $lookup[Recorder::LOOKUP_CONTEXTS],
        'hit' => (bool) $lookup[Recorder::LOOKUP_HIT],
        'ms' => self::toMs($lookup[Recorder::LOOKUP_DURATION]),
        'round_trips' => $trips,
        'read_trips' => $attributed['read_trips'],
        'write_trips' => $attributed['write_trips'],
        'reads' => $attributed['reads'],
        'writes' => $attributed['writes'],
        // Every redirect returned during the lookup is one extra step of the
        // chain, and the steps are sequential by construction.
        'redirect_steps' => $attributed['redirects'],
      ];
      $analysed[] = $entry;

      if (isset($bins[$bin])) {
        $bins[$bin]['lookups']++;
      }

      $signature = $bin . '::' . $keys;
      $byKeys[$signature] ??= [
        'bin' => $bin,
        'keys' => $keys,
        'count' => 0,
        'round_trips' => 0,
        'read_trips' => 0,
        'hits' => 0,
        'ms' => 0.0,
        'redirect_steps' => 0,
        'contexts' => [],
      ];
      $byKeys[$signature]['count']++;
      $byKeys[$signature]['round_trips'] += $trips;
      $byKeys[$signature]['read_trips'] += $attributed['read_trips'];
      $byKeys[$signature]['hits'] += $entry['hit'] ? 1 : 0;
      $byKeys[$signature]['ms'] += $entry['ms'];
      $byKeys[$signature]['redirect_steps'] = max($byKeys[$signature]['redirect_steps'], $entry['redirect_steps']);
      $byKeys[$signature]['contexts'] = array_values(array_unique(array_merge(
        $byKeys[$signature]['contexts'],
        $entry['contexts'],
      )));

      foreach ($entry['contexts'] as $token) {
        $contexts[$token] ??= ['context' => $token, 'lookups' => 0, 'elements' => []];
        $contexts[$token]['lookups']++;
        $contexts[$token]['elements'][$signature] = TRUE;
      }
    }

    foreach ($byKeys as $signature => $data) {
      $byKeys[$signature]['ms'] = round($data['ms'], 1);
      $byKeys[$signature]['amplification'] = round($data['read_trips'] / $data['count'], 1);
    }

    uasort($byKeys, static fn (array $a, array $b): int => $b['round_trips'] <=> $a['round_trips']);

    foreach ($contexts as $name => $data) {
      $contexts[$name]['elements'] = count($data['elements']);
    }
    uasort($contexts, static fn (array $a, array $b): int => $b['lookups'] <=> $a['lookups']);

    return [
      'lookups' => $analysed,
      'hot' => array_values(array_slice($byKeys, 0, 25)),
      'contexts' => array_values($contexts),
      // Averaged over the lookups that actually reached a backend. Many
      // lookups are served from a memory backed variation cache and cost
      // nothing, and including them would drag the figure below one and make
      // an expensive redirect chain look cheap.
      'amplification' => $backed > 0 ? round($readTrips / $backed, 1) : NULL,
      'backed_lookups' => $backed,
      'free_lookups' => count($lookups) - $backed,
    ];
  }

  /**
   * Spreads the cost of a batched backend call over the lookups it answered.
   *
   * Every operation of a batch is recorded against one member, because that is
   * the only one the recorder had open when the call was made. Left that way,
   * one fragment of the batch carries all of its round trips and the rest carry
   * none: the fragment table names a cost that belongs to the whole batch, and
   * amplification divides the batch's trips by a single lookup.
   *
   * The remainder is handed to the first members rather than dropped, so the
   * spread total is exactly the recorded total and the per-bin figures still
   * add up.
   *
   * @param array $perLookup
   *   Operations attributed to each lookup index.
   * @param array $lookups
   *   The recorded lookups.
   *
   * @return array
   *   The attribution, with batched costs spread over their members.
   */
  private function spreadBatches(array $perLookup, array $lookups): array {
    $members = [];
    foreach ($lookups as $index => $lookup) {
      $batch = $lookup[Recorder::LOOKUP_BATCH] ?? -1;
      if ($batch >= 0) {
        $members[$batch][] = $index;
      }
    }

    foreach ($members as $indexes) {
      $size = count($indexes);
      if ($size < 2) {
        continue;
      }

      $totals = ['read_trips' => 0, 'write_trips' => 0, 'reads' => 0, 'writes' => 0, 'redirects' => 0];
      foreach ($indexes as $index) {
        foreach ($totals as $key => $value) {
          $totals[$key] = $value + ($perLookup[$index][$key] ?? 0);
        }
      }

      foreach ($indexes as $position => $index) {
        $share = [];
        foreach ($totals as $key => $total) {
          // The first (total % size) members take one extra, so nothing is
          // lost to integer division.
          $share[$key] = intdiv($total, $size) + ($position < $total % $size ? 1 : 0);
        }
        $perLookup[$index] = $share;
      }
    }

    return $perLookup;
  }

  /**
   * Keeps a bounded, display ready list of individual operations.
   *
   * @param array $ops
   *   The recorded operations.
   *
   * @return array
   *   The operations to show in the detail view.
   */
  private function summariseOperations(array $ops): array {
    $kept = [];
    foreach (array_slice($ops, 0, self::MAX_OPERATIONS_KEPT) as $op) {
      $kept[] = [
        'bin' => $op[Recorder::OP_BIN],
        'op' => $op[Recorder::OP_NAME],
        'tier' => $op[Recorder::OP_TIER],
        'locality' => $op[Recorder::OP_LOCALITY],
        'requested' => $op[Recorder::OP_REQUESTED],
        'hits' => $op[Recorder::OP_HITS],
        'redirects' => $op[Recorder::OP_REDIRECTS],
        'round_trips' => $op[Recorder::OP_ROUND_TRIPS],
        'ms' => self::toMs($op[Recorder::OP_DURATION]),
        'cid' => $this->redactor->redact($op[Recorder::OP_CID]),
        'lookup' => $op[Recorder::OP_LOOKUP],
      ];
    }
    return $kept;
  }

  /**
   * Summarises which localities a bin was served from.
   *
   * @param array $localities
   *   The distinct localities observed.
   *
   * @return string
   *   A single locality, or "mixed" when a bin spans several.
   */
  private static function describeLocality(array $localities): string {
    $localities = array_values(array_filter($localities));
    return match (count($localities)) {
      0 => BackendProfile::UNKNOWN,
      1 => $localities[0],
      default => 'mixed',
    };
  }

  /**
   * Computes a percentage, guarding against an empty denominator.
   *
   * @param int $part
   *   The numerator.
   * @param int $whole
   *   The denominator.
   *
   * @return int|null
   *   The percentage, or NULL when there is nothing to divide.
   */
  private static function rate(int $part, int $whole): ?int {
    if ($whole <= 0) {
      return NULL;
    }
    return (int) round(min($whole, max(0, $part)) / $whole * 100);
  }

  /**
   * Converts nanoseconds to milliseconds.
   *
   * @param int $ns
   *   A duration in nanoseconds.
   *
   * @return float
   *   The duration in milliseconds, rounded to one decimal.
   */
  private static function toMs(int $ns): float {
    return round($ns / 1000000, 1);
  }

}
