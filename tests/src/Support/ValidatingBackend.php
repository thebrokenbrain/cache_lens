<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Support;

use Drupal\cache_lens\Recorder\RecorderInterface;

/**
 * A backend that validates cache tags from inside its own read.
 *
 * This is the shape that matters and that a plain array double cannot
 * reproduce: every real backend asks the checksum provider whether the tags of
 * what it just read are still valid, and it does so inside the call the
 * instrumentation is timing. Without a double that behaves this way there is
 * no way to tell whether the wrapper subtracts that nested time or charges it
 * twice.
 *
 * @see \Drupal\redis\Cache\CacheBase::expandEntry()
 * @see \Drupal\Core\Cache\DatabaseBackend::prepareItem()
 */
final class ValidatingBackend extends ArrayBackend {

  /**
   * Constructs a ValidatingBackend.
   *
   * @param \Drupal\cache_lens\Recorder\RecorderInterface $recorder
   *   The recorder the nested validation reports to.
   * @param int $validationNs
   *   How long each read should claim its tag validation took.
   */
  public function __construct(
    private readonly RecorderInterface $recorder,
    private readonly int $validationNs = 1_000_000,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getMultiple(&$cids, $allow_invalid = FALSE) {
    // Reported before the read returns, which is where a real backend reports
    // it: from inside the call the wrapper is timing.
    $this->recorder->recordChecksum(1, $this->validationNs, TRUE);

    return parent::getMultiple($cids, $allow_invalid);
  }

}
