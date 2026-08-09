<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Storage;

/**
 * Keeps recent samples so the user interface has something to show.
 *
 * Samples are deliberately never written to Redis, which would mean measuring
 * Redis with Redis, nor to the site database, which would both contaminate the
 * measurement and grow a production table.
 */
interface SampleStorageInterface {

  /**
   * Stores one analysed sample.
   *
   * @param array $sample
   *   The analysed sample.
   */
  public function save(array $sample): void;

  /**
   * Lists recent samples, newest first, without their operation detail.
   *
   * @param int $limit
   *   The maximum number of summaries to return.
   *
   * @return array
   *   The sample summaries.
   */
  public function listSummaries(int $limit = 100): array;

  /**
   * Loads one full sample.
   *
   * @param string $id
   *   The sample identifier.
   *
   * @return array|null
   *   The sample, or NULL when it has expired or never existed.
   */
  public function load(string $id): ?array;

  /**
   * Removes every stored sample.
   */
  public function clear(): void;

  /**
   * Reports whether this storage can be used in the current environment.
   *
   * @return bool
   *   TRUE when the storage is usable.
   */
  public function isAvailable(): bool;

  /**
   * Describes the storage for the user interface.
   *
   * @return string
   *   A short human readable description.
   */
  public function describe(): string;

}
