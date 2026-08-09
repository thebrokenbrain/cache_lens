<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Cache;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheRedirect;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Cache\ChainedFastBackend;
use Drupal\cache_lens\Recorder\RecorderInterface;

/**
 * Wraps a cache backend and records every operation performed on it.
 *
 * Instrumentation is by composition, never by inheritance, so the wrapper
 * works with Redis, Memcache, the database or anything written in the future.
 *
 * Two rules hold in every method: the real operation runs before anything is
 * recorded, and the recording is wrapped so that a failure inside the module
 * can never cost the caller its value.
 */
final class InstrumentedBackend implements CacheBackendInterface, CacheTagsInvalidatorInterface {

  /**
   * Operation name given to reading the chained bin's last write timestamp.
   */
  public const CHAIN_PROBE = 'chainProbe';

  /**
   * Operation name given to stamping the chained bin's last write timestamp.
   *
   * Separate from the read because the two are indistinguishable once
   * recorded — both carry one key and no hits — and a report that cannot tell
   * them apart describes a successful write as a failed read. On any page that
   * writes to a chained bin, which is nearly all of them, that filled the
   * operations table with red "not there" rows for work that went perfectly.
   */
  public const CHAIN_STAMP = 'chainStamp';

  /**
   * Operations whose real cost a trip counter can be trusted to report.
   *
   * Reads only, and for a reason that had to be measured rather than assumed.
   * Relay's counter increments once per command it could not answer locally,
   * but it records nothing at all for commands issued inside a transaction:
   * a hundred consecutive MULTI blocks moved the counter by zero. Reads go out
   * one command at a time and are counted exactly; writes go out inside a
   * transaction and are invisible to it, so those keep being derived.
   */
  private const MEASURABLE_OPS = ['get' => TRUE, 'getMultiple' => TRUE];

  /**
   * The profile describing where the wrapped backend lives.
   */
  private readonly BackendProfile $profile;

  /**
   * Cache ID of the chained last write timestamp, when this is an L2 tier.
   */
  private readonly ?string $timestampCid;

  /**
   * The measured trip counter as it stood when the current operation began.
   *
   * NULL when nothing is being measured, which is every backend except Relay.
   */
  private ?int $tripsAtStart = NULL;

  /**
   * Whether this bin's once-per-request first read surcharge has been charged.
   *
   * The redis backends read their "last delete all" stamp the first time a
   * read brings anything back, and memoise it on the instance for the rest of
   * the request. It is one real trip per bin, and the wrapper is one per bin,
   * so the flag lives here.
   */
  private bool $firstReadCharged = FALSE;

  /**
   * Time already spent validating cache tags when this operation began.
   *
   * NULL while nothing has been measured yet, or when the recorder cannot
   * report it.
   */
  private ?int $checksumNsAtStart = NULL;

  /**
   * Constructs an InstrumentedBackend.
   *
   * @param \Drupal\Core\Cache\CacheBackendInterface $inner
   *   The real backend doing the work.
   * @param string $bin
   *   The cache bin name.
   * @param \Drupal\cache_lens\Recorder\RecorderInterface $recorder
   *   The recorder collecting the request.
   * @param string $tier
   *   The chained tier this backend serves: "l1", "l2" or "".
   * @param \Drupal\cache_lens\Cache\BackendProfile|null $profile
   *   An explicit profile, used when the caller knows more about the backend
   *   than the class name reveals. Defaults to automatic classification.
   * @param \Drupal\cache_lens\Cache\RelayTripCounter|null $trips
   *   A counter that measures round trips instead of deriving them. Only Relay
   *   provides one, because only Relay can answer a read without leaving the
   *   process and no table can predict when it will.
   */
  public function __construct(
    private readonly CacheBackendInterface $inner,
    private readonly string $bin,
    private readonly RecorderInterface $recorder,
    private readonly string $tier = '',
    ?BackendProfile $profile = NULL,
    private readonly ?RelayTripCounter $trips = NULL,
  ) {
    $this->profile = $profile ?? BackendProfile::forBackend($inner);

    // The last write timestamp of a chained bin is fetched through the
    // consistent backend on every request. It is instrumentation of Drupal's
    // own making rather than a read of site data, and counting it as an L2 hit
    // makes every chained bin look as though its fast tier had been discarded.
    $this->timestampCid = $tier === 'l2'
      ? ChainedFastBackend::LAST_WRITE_TIMESTAMP_PREFIX . 'cache_' . $bin
      : NULL;

    try {
      $recorder->registerBackend(
        $bin,
        $tier,
        $this->profile->backendClass,
        $this->profile->label,
        $this->profile->locality,
        $this->profile->estimated,
      );
    }
    catch (\Throwable) {
      // Fail open, as everywhere else.
    }
  }

  /**
   * Returns the wrapped backend.
   *
   * @return \Drupal\Core\Cache\CacheBackendInterface
   *   The real backend.
   */
  public function getInnerBackend(): CacheBackendInterface {
    return $this->inner;
  }

  /**
   * Returns the profile of the wrapped backend.
   *
   * @return \Drupal\cache_lens\Cache\BackendProfile
   *   The backend profile.
   */
  public function getProfile(): BackendProfile {
    return $this->profile;
  }

  /**
   * {@inheritdoc}
   */
  public function get($cid, $allow_invalid = FALSE) {
    $start = $this->begin();
    $result = $this->inner->get($cid, $allow_invalid);
    $elapsed = hrtime(TRUE) - $start;

    // Redis returns NULL rather than FALSE for a missing last write timestamp,
    // so a plain "not FALSE" test scores a miss as a hit.
    $hit = $result !== FALSE && $result !== NULL;
    $redirect = $hit && ($result->data ?? NULL) instanceof CacheRedirect;

    $op = $this->timestampCid !== NULL && $cid === $this->timestampCid
      ? self::CHAIN_PROBE
      : 'get';

    $this->record($op, 1, $hit ? 1 : 0, $elapsed, (string) $cid, $redirect ? 1 : 0);
    return $result;
  }

  /**
   * {@inheritdoc}
   */
  public function getMultiple(&$cids, $allow_invalid = FALSE) {
    $requested = count($cids);
    $first = $requested > 0 ? (string) reset($cids) : '';

    $start = $this->begin();
    $result = $this->inner->getMultiple($cids, $allow_invalid);
    $elapsed = hrtime(TRUE) - $start;

    $redirects = 0;
    foreach ($result as $item) {
      if (($item->data ?? NULL) instanceof CacheRedirect) {
        $redirects++;
      }
    }

    $this->record('getMultiple', $requested, count($result), $elapsed, $first, $redirects);
    return $result;
  }

  /**
   * {@inheritdoc}
   */
  public function set($cid, $data, $expire = Cache::PERMANENT, array $tags = []) {
    $start = $this->begin();
    $this->inner->set($cid, $data, $expire, $tags);

    // The chained backend stamps this key after every write to the bin. It is
    // a real round trip and is counted as one, but it is not a write of site
    // data and must not be mixed into the write figures.
    $op = $this->timestampCid !== NULL && $cid === $this->timestampCid
      ? self::CHAIN_STAMP
      : 'set';

    $this->record($op, 1, 0, hrtime(TRUE) - $start, (string) $cid);
  }

  /**
   * {@inheritdoc}
   */
  public function setMultiple(array $items) {
    $start = $this->begin();
    $this->inner->setMultiple($items);
    $this->record('setMultiple', count($items), 0, hrtime(TRUE) - $start, (string) array_key_first($items));
  }

  /**
   * {@inheritdoc}
   */
  public function delete($cid) {
    $start = $this->begin();
    $this->inner->delete($cid);
    $this->record('delete', 1, 0, hrtime(TRUE) - $start, (string) $cid);
  }

  /**
   * {@inheritdoc}
   */
  public function deleteMultiple(array $cids) {
    $start = $this->begin();
    $this->inner->deleteMultiple($cids);
    $this->record('deleteMultiple', count($cids), 0, hrtime(TRUE) - $start, (string) ($cids[array_key_first($cids)] ?? ''));
  }

  /**
   * {@inheritdoc}
   */
  public function deleteAll() {
    $start = $this->begin();
    $this->inner->deleteAll();
    // Emptying the bin rewrites the stamp the surcharge pays for, so the next
    // read has to fetch it again.
    $this->firstReadCharged = FALSE;
    $this->record('deleteAll', 1, 0, hrtime(TRUE) - $start, '');
  }

  /**
   * {@inheritdoc}
   */
  public function invalidate($cid) {
    $start = $this->begin();
    $this->inner->invalidate($cid);
    $this->record('invalidate', 1, 0, hrtime(TRUE) - $start, (string) $cid);
  }

  /**
   * {@inheritdoc}
   */
  public function invalidateMultiple(array $cids) {
    $start = $this->begin();
    $this->inner->invalidateMultiple($cids);
    $this->record('invalidateMultiple', count($cids), 0, hrtime(TRUE) - $start, (string) ($cids[array_key_first($cids)] ?? ''));
  }

  /**
   * {@inheritdoc}
   */
  public function invalidateAll() {
    $start = $this->begin();
    $this->inner->invalidateAll();
    $this->record('invalidateAll', 1, 0, hrtime(TRUE) - $start, '');
  }

  /**
   * {@inheritdoc}
   */
  public function garbageCollection() {
    $start = $this->begin();
    $this->inner->garbageCollection();
    $this->record('garbageCollection', 1, 0, hrtime(TRUE) - $start, '');
  }

  /**
   * {@inheritdoc}
   */
  public function removeBin() {
    $start = $this->begin();
    $this->inner->removeBin();
    $this->record('removeBin', 1, 0, hrtime(TRUE) - $start, '');
  }

  /**
   * {@inheritdoc}
   */
  public function invalidateTags(array $tags) {
    // Bins that invalidate tags are discovered with an instanceof check, so the
    // wrapper must always satisfy it and then forward only when the real
    // backend can actually do the work. Skipping this would silently break
    // cache tag invalidation for chained bins.
    if (!$this->inner instanceof CacheTagsInvalidatorInterface) {
      return;
    }

    $start = $this->begin();
    $this->inner->invalidateTags($tags);
    $this->record('invalidateTags', count($tags), 0, hrtime(TRUE) - $start, '');
  }

  /**
   * Forwards any backend specific method the interfaces do not cover.
   *
   * @param string $name
   *   The method name.
   * @param array $arguments
   *   The method arguments.
   *
   * @return mixed
   *   Whatever the real backend returns.
   */
  public function __call(string $name, array $arguments) {
    return $this->inner->{$name}(...$arguments);
  }

  /**
   * Marks the start of an operation, in time and in round trips.
   *
   * @return int
   *   The high resolution clock reading to measure the duration against.
   */
  private function begin(): int {
    $this->tripsAtStart = $this->trips?->misses();
    $this->checksumNsAtStart = $this->checksumNanoseconds();

    return hrtime(TRUE);
  }

  /**
   * Reads the running total of time spent validating cache tags.
   *
   * @return int|null
   *   Nanoseconds so far, or NULL when the recorder cannot report it.
   */
  private function checksumNanoseconds(): ?int {
    try {
      return $this->recorder->checksumNanoseconds();
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * Removes from an operation the time its own tag validation took.
   *
   * A backend validates the tags of everything it just read, from inside the
   * call this wrapper is timing. That time is already reported on its own, as
   * the "cache tags" row, so leaving it in here charged the same milliseconds
   * twice and made the headline "time in cache" the sum of both. Measured on a
   * real page it inflated the figure by between five and six per cent, and by
   * more on the site the module warns about, where every validation is a
   * database query.
   *
   * Only the time is moved. The round trips stay where they are: they are what
   * makes the count reconcile with what the server reports.
   *
   * @param int $durationNs
   *   The measured duration of the operation.
   *
   * @return int
   *   The duration with the nested validation taken out.
   */
  private function withoutChecksumTime(int $durationNs): int {
    // Checked before asking again: with no opening reading there is nothing to
    // subtract, and a second call would be work thrown away.
    if ($this->checksumNsAtStart === NULL) {
      return $durationNs;
    }

    $now = $this->checksumNanoseconds();

    return $now === NULL
      ? $durationNs
      : max(0, $durationNs - max(0, $now - $this->checksumNsAtStart));
  }

  /**
   * Counts how many of an operation's items had to leave the process.
   *
   * Relay's counter answers "did this have to go to the server", once per item
   * it could not serve locally — not "how many commands did that take". Those
   * are different questions and only the first one needs measuring: a write
   * that leaves still costs the same four commands it always did, so the
   * measurement says how many items went out and the table says what going out
   * costs.
   *
   * @return int|null
   *   How many items reached the server, or NULL when nothing is measured.
   */
  private function itemsThatLeft(): ?int {
    if ($this->trips === NULL || $this->tripsAtStart === NULL) {
      return NULL;
    }

    $now = $this->trips->misses();

    return $now === NULL ? NULL : max(0, $now - $this->tripsAtStart);
  }

  /**
   * Decides whether this read owes the backend's first-read surcharge.
   *
   * Charged once per wrapper, which is once per bin and tier, and only for a
   * read: the stamp is fetched from inside the code that expands a returned
   * entry, so a write or a miss never triggers it.
   *
   * @param string $op
   *   The operation name.
   *
   * @return bool
   *   TRUE when one extra trip belongs to this operation.
   */
  private function chargeFirstRead(string $op): bool {
    if ($this->firstReadCharged || !$this->profile->chargesFirstRead) {
      return FALSE;
    }
    if (!isset(self::MEASURABLE_OPS[$op])) {
      return FALSE;
    }

    $this->firstReadCharged = TRUE;

    return TRUE;
  }

  /**
   * Hands one operation to the recorder, swallowing any failure.
   *
   * @param string $op
   *   The operation name.
   * @param int $requested
   *   How many cache IDs were involved.
   * @param int $hits
   *   How many cache IDs came back.
   * @param int $durationNs
   *   The measured wall time in nanoseconds.
   * @param string $cid
   *   A representative cache ID.
   * @param int $redirects
   *   How many returned entries were cache redirects rather than data.
   */
  private function record(string $op, int $requested, int $hits, int $durationNs, string $cid, int $redirects = 0): void {
    try {
      $durationNs = $this->withoutChecksumTime($durationNs);

      // How many items left the process is measured where it can be, because
      // Relay's in-process cache decides that per item and no table can
      // predict it. What each departure costs is still the table's answer.
      $left = isset(self::MEASURABLE_OPS[$op]) ? $this->itemsThatLeft() : NULL;
      $roundTrips = match (TRUE) {
        $left === NULL => $this->profile->roundTrips($op, $requested),
        // Nothing left the process, so nothing was a round trip. This is the
        // case the derived figure got wrong, and got wrong by everything.
        $left === 0 => 0,
        default => $this->profile->roundTrips($op, $left),
      };

      // The backend's own once-per-request read of its "last delete all"
      // stamp, which happens inside the first read that brings anything back.
      // Only added when the figure was derived: a measured counter has already
      // seen that command and adding it again would double count.
      if ($left === NULL && $hits > 0 && $this->chargeFirstRead($op)) {
        $roundTrips++;
      }

      $this->recorder->recordOperation(
        $this->bin,
        $op,
        $this->tier,
        $this->profile->locality,
        $requested,
        $hits,
        $roundTrips,
        $durationNs,
        $cid,
        $redirects,
      );
    }
    catch (\Throwable) {
      // Fail open. Losing a data point is always preferable to losing a page.
      try {
        $this->recorder->recordFailure();
      }
      catch (\Throwable) {
        // Nothing left to do; the operation itself already succeeded.
      }
    }
  }

}
