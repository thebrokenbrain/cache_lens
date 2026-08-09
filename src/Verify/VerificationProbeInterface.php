<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Verify;

/**
 * Reads what the cache server itself says it did.
 *
 * Everything else in the module derives round trips from the operation and the
 * backend. That derivation is only as good as the table it is derived from,
 * and a table can be wrong, out of date, or simply not cover the backend in
 * front of it. A probe asks the server, so the derived figure can be checked
 * against something that was not derived at all.
 */
interface VerificationProbeInterface {

  /**
   * Reports whether the probe can talk to the server.
   *
   * @return bool
   *   TRUE when a snapshot can be taken.
   */
  public function isAvailable(): bool;

  /**
   * Takes a reading of the server's own counters.
   *
   * @return array|null
   *   A reading, or NULL when the server cannot be asked. Every key is
   *   required, because the consumer compares two readings and cannot fill in
   *   what one of them omitted:
   *   - commands: total commands executed since the server started.
   *   - by_command: command name to execution count.
   *   - clients: how many clients were connected, which is what decides
   *     whether the difference between two readings describes this request
   *     alone.
   *   - bytes_in: bytes the server has received from clients.
   *   - bytes_out: bytes the server has sent to clients. Together with
   *     bytes_in this is the half of the cost that round trips cannot see:
   *     turning on payload compression leaves the trip count untouched and
   *     moves these by a large factor.
   */
  public function snapshot(): ?array;

  /**
   * Names what this probe is measuring, for the report.
   *
   * @return string
   *   A short human readable description.
   */
  public function describe(): string;

}
