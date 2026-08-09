<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Recorder;

use Drupal\cache_lens\Verify\VerificationProbeInterface;

/**
 * Buffers cache activity in flat arrays for the duration of the request.
 *
 * Operations are stored as positional arrays rather than objects: a busy
 * authenticated request can perform several hundred cache operations and one
 * object per operation would put real pressure on the garbage collector.
 */
final class Recorder implements RecorderInterface {

  /**
   * Positional keys of a recorded operation.
   */
  public const OP_BIN = 0;
  public const OP_NAME = 1;
  public const OP_TIER = 2;
  public const OP_LOCALITY = 3;
  public const OP_REQUESTED = 4;
  public const OP_HITS = 5;
  public const OP_ROUND_TRIPS = 6;
  public const OP_DURATION = 7;
  public const OP_CID = 8;
  public const OP_LOOKUP = 9;
  public const OP_REDIRECTS = 10;

  /**
   * Positional keys of a recorded lookup.
   */
  public const LOOKUP_BIN = 0;
  public const LOOKUP_KEYS = 1;
  public const LOOKUP_CONTEXTS = 2;
  public const LOOKUP_OP = 3;
  public const LOOKUP_HIT = 4;
  public const LOOKUP_DURATION = 5;
  public const LOOKUP_BATCH = 6;

  /**
   * The longest cache ID kept, to bound memory on pathological keys.
   */
  private const CID_LIMIT = 512;

  /**
   * Recorded operations.
   *
   * @var array<int, array>
   */
  private array $ops = [];

  /**
   * Recorded logical lookups.
   *
   * @var array<int, array>
   */
  private array $lookups = [];

  /**
   * Stack of open lookup handles.
   *
   * @var array<int, int>
   */
  private array $openLookups = [];

  /**
   * Aggregated cache tag checksum activity.
   *
   * @var array{count: int, tags: int, duration: int, queries: int}
   */
  private array $checksums = [
    'count' => 0,
    'tags' => 0,
    'duration' => 0,
    'queries' => 0,
  ];

  /**
   * The backends serving each bin, keyed by bin and tier.
   *
   * @var array<string, array>
   */
  private array $backends = [];

  /**
   * The server's own counters when measurement began.
   *
   * NULL while no reading has been attempted, FALSE when one was attempted and
   * the server could not answer, so a failed probe is never retried on every
   * bin.
   *
   * @var array|false|null
   */
  private array|FALSE|NULL $openingReading = NULL;

  /**
   * Number of swallowed instrumentation failures.
   */
  private int $failures = 0;

  /**
   * Whether the buffer hit its cap.
   */
  private bool $truncated = FALSE;

  /**
   * Whether the recorder is still collecting.
   */
  private bool $collecting = TRUE;

  /**
   * CPU usage when the recorder was built.
   *
   * Under PHP-FPM getrusage() reports the worker process since it started, not
   * the current request, so a single reading at the end would report the CPU
   * of every request that worker has ever served. Only the difference between
   * two readings means anything.
   *
   * @var array|null
   */
  private readonly ?array $usageAtStart;

  /**
   * Constructs a Recorder.
   *
   * @param int $maxOperations
   *   The hard cap on recorded operations.
   * @param int $failureThreshold
   *   How many swallowed failures stop collection.
   * @param \Drupal\cache_lens\Verify\VerificationProbeInterface|null $probe
   *   Reads the cache server's own counters, so the derived trip figures can
   *   be checked against something that was not derived.
   */
  public function __construct(
    private readonly int $maxOperations = 5000,
    private readonly int $failureThreshold = 25,
    private readonly ?VerificationProbeInterface $probe = NULL,
  ) {
    // The recorder is built when the first cache bin is wrapped, which is
    // early enough for the difference to cover the part of the request that
    // does any work.
    $usage = \function_exists('getrusage') ? getrusage() : NULL;
    $this->usageAtStart = is_array($usage) ? $usage : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function recordOperation(string $bin, string $op, string $tier, string $locality, int $requested, int $hits, int $roundTrips, int $durationNs, string $cid, int $redirects = 0): void {
    if (!$this->collecting) {
      return;
    }
    if (count($this->ops) >= $this->maxOperations) {
      $this->truncated = TRUE;
      $this->collecting = FALSE;
      return;
    }

    $this->ops[] = [
      self::OP_BIN => $bin,
      self::OP_NAME => $op,
      self::OP_TIER => $tier,
      self::OP_LOCALITY => $locality,
      self::OP_REQUESTED => $requested,
      self::OP_HITS => $hits,
      self::OP_ROUND_TRIPS => $roundTrips,
      self::OP_DURATION => $durationNs,
      self::OP_CID => strlen($cid) > self::CID_LIMIT ? substr($cid, 0, self::CID_LIMIT) : $cid,
      self::OP_LOOKUP => $this->openLookups === [] ? -1 : $this->openLookups[array_key_last($this->openLookups)],
      self::OP_REDIRECTS => $redirects,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function registerBackend(string $bin, string $tier, string $class, string $label, string $locality, bool $estimated): void {
    // The opening reading is taken here rather than in the constructor: the
    // probe needs a connection to already exist, and the first remote bin being
    // wrapped is the earliest moment that is true.
    if ($this->openingReading === NULL && $locality === 'remote' && $this->probe !== NULL) {
      $this->openingReading = $this->probe->snapshot() ?? FALSE;
    }

    $this->backends[$bin . '/' . $tier] = [
      'bin' => $bin,
      'tier' => $tier,
      'class' => $class,
      'label' => $label,
      'locality' => $locality,
      'estimated' => $estimated,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function openLookup(string $bin, array $keys, array $contexts, string $op, int $batch = -1): int {
    if (!$this->collecting) {
      return -1;
    }

    $this->lookups[] = [
      self::LOOKUP_BIN => $bin,
      self::LOOKUP_KEYS => implode(':', $keys),
      self::LOOKUP_CONTEXTS => array_values($contexts),
      self::LOOKUP_OP => $op,
      self::LOOKUP_HIT => FALSE,
      self::LOOKUP_DURATION => 0,
      self::LOOKUP_BATCH => $batch,
    ];

    $handle = array_key_last($this->lookups);
    $this->openLookups[] = $handle;
    return $handle;
  }

  /**
   * {@inheritdoc}
   */
  public function openLookupBatch(string $bin, array $entries, string $op): array {
    if (!$this->collecting || $entries === []) {
      return [];
    }

    // The batch is identified by the handle its first member gets, which is
    // unique across bins because handles index one flat list.
    $batch = count($this->lookups);

    $handles = [];
    foreach ($entries as $index => $entry) {
      $handles[$index] = $this->openLookup(
        $bin,
        (array) ($entry['keys'] ?? []),
        (array) ($entry['contexts'] ?? []),
        $op,
        $batch,
      );
    }

    return $handles;
  }

  /**
   * {@inheritdoc}
   */
  public function closeLookup(int $handle, bool $hit, int $durationNs): void {
    if ($handle < 0 || !isset($this->lookups[$handle])) {
      return;
    }

    $this->lookups[$handle][self::LOOKUP_HIT] = $hit;
    $this->lookups[$handle][self::LOOKUP_DURATION] = $durationNs;

    // Only touched when this handle is genuinely still open. Popping blindly
    // until the handle turned up was wrong as soon as batches arrived: closing
    // a batch closes its members in order, the first close takes the whole
    // batch off the stack, and the second then ate whatever was underneath —
    // the lookup that was open around the batch. Everything recorded after
    // that was attributed to nothing.
    $position = array_search($handle, $this->openLookups, TRUE);
    if ($position === FALSE) {
      return;
    }

    // This handle and anything left above it by a lookup that never closed.
    array_splice($this->openLookups, $position);
  }

  /**
   * {@inheritdoc}
   */
  public function checksumNanoseconds(): int {
    return $this->checksums['duration'];
  }

  /**
   * {@inheritdoc}
   */
  public function recordChecksum(int $tagCount, int $durationNs, bool $queried): void {
    if (!$this->collecting) {
      return;
    }
    $this->checksums['count']++;
    $this->checksums['tags'] += $tagCount;
    $this->checksums['duration'] += $durationNs;
    if ($queried) {
      $this->checksums['queries']++;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function recordFailure(): void {
    if (++$this->failures >= $this->failureThreshold) {
      $this->collecting = FALSE;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function isCollecting(): bool {
    return $this->collecting;
  }

  /**
   * {@inheritdoc}
   */
  public function drain(): array {
    $data = [
      'ops' => $this->ops,
      'backends' => array_values($this->backends),
      'lookups' => $this->lookups,
      'checksums' => $this->checksums,
      'failures' => $this->failures,
      'truncated' => $this->truncated,
      'cpu_ms' => $this->cpuMilliseconds(),
      'verification' => $this->verify(),
    ];

    // Everything is cleared, not only the two largest arrays: a second drain
    // that re-reported the same checksum totals would be a quiet trap for any
    // future caller.
    $this->ops = [];
    $this->lookups = [];
    $this->openLookups = [];
    $this->backends = [];
    $this->checksums = ['count' => 0, 'tags' => 0, 'duration' => 0, 'queries' => 0];

    return $data;
  }

  /**
   * Closes the reading of the server's own counters.
   *
   * @return array|null
   *   What the server says it did, or NULL when it could not be asked.
   */
  private function verify(): ?array {
    if (!is_array($this->openingReading) || $this->probe === NULL) {
      return NULL;
    }

    $closing = $this->probe->snapshot();
    if ($closing === NULL) {
      return NULL;
    }

    // Read once. A second drain would otherwise compare a fresh closing
    // reading against the original opening one and report the whole request
    // again, plus anything that happened since.
    $opening = $this->openingReading;
    $this->openingReading = FALSE;

    // The total is summed from the breakdown rather than taken from the raw
    // difference. Both readings issue their own INFO calls inside the measured
    // window, and subtracting a fixed allowance for them was both wrong and
    // impossible to check: it left the headline disagreeing with the column
    // underneath it. Dropping INFO from the breakdown and summing what remains
    // removes the module's own traffic exactly, and guarantees the two agree.
    $byCommand = [];
    $commands = 0;
    foreach ($closing['by_command'] as $name => $calls) {
      if ($name === 'info') {
        continue;
      }
      $delta = $calls - ($opening['by_command'][$name] ?? 0);
      if ($delta > 0) {
        $byCommand[$name] = $delta;
        $commands += $delta;
      }
    }
    arsort($byCommand);

    return [
      'server' => $this->probe->describe(),
      'commands' => $commands,
      'by_command' => $byCommand,
      // One connected client means nothing else could have contributed to the
      // difference, which is the only case where it is exact.
      'isolated' => $closing['clients'] <= 1 && $opening['clients'] <= 1,
      'clients' => $closing['clients'],
      // Bytes carry the same caveat as the command counts: they are the
      // server's totals, so with other clients connected they are an upper
      // bound rather than this request alone.
      'bytes_in' => max(0, ($closing['bytes_in'] ?? 0) - ($opening['bytes_in'] ?? 0)),
      'bytes_out' => max(0, ($closing['bytes_out'] ?? 0) - ($opening['bytes_out'] ?? 0)),
    ];
  }

  /**
   * Measures the CPU consumed since the recorder was built.
   *
   * @return float|null
   *   User plus system CPU time in milliseconds, or NULL when unavailable.
   */
  private function cpuMilliseconds(): ?float {
    if ($this->usageAtStart === NULL || !\function_exists('getrusage')) {
      return NULL;
    }

    $now = getrusage();
    if (!is_array($now)) {
      return NULL;
    }

    $spent = static fn (array $usage): float =>
      ($usage['ru_utime.tv_sec'] ?? 0) * 1000
      + ($usage['ru_utime.tv_usec'] ?? 0) / 1000
      + ($usage['ru_stime.tv_sec'] ?? 0) * 1000
      + ($usage['ru_stime.tv_usec'] ?? 0) / 1000;

    return round(max(0.0, $spent($now) - $spent($this->usageAtStart)), 1);
  }

}
