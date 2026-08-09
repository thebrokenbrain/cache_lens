<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\cache_lens\StatusRequirements;

/**
 * Contributes the module's rows to the status report on Drupal 11.3 and later.
 *
 * From 11.3 core collects runtime requirements through this hook and, when a
 * module marks its procedural hook_requirements() with LegacyRequirementsHook,
 * stops calling the procedural one altogether. Without this class the module
 * simply disappeared from /admin/reports/status on the newer branch, taking
 * with it the answer to "is sampling even on, and can it write anywhere?".
 *
 * On Drupal 10 nothing reflects on this class, so the Hook attribute is never
 * resolved and the file costs nothing; the procedural hook in the .install file
 * serves that branch.
 */
final class CacheLensRequirements {

  /**
   * Implements hook_runtime_requirements().
   *
   * @return array
   *   The requirement rows.
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    return (new StatusRequirements())->build();
  }

}
