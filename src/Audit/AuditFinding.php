<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Audit;

/**
 * One result of the configuration audit.
 */
final class AuditFinding {

  /**
   * Something is costing round trips and can be fixed.
   */
  public const CRITICAL = 'critical';

  /**
   * Something is probably not what the operator intended.
   */
  public const WARNING = 'warning';

  /**
   * The setting is correct.
   */
  public const OK = 'ok';

  /**
   * Neutral information about the current setup.
   */
  public const INFO = 'info';

  /**
   * Constructs an AuditFinding.
   *
   * @param string $id
   *   A stable machine name.
   * @param string $severity
   *   One of the severity constants.
   * @param string|\Stringable $title
   *   A short title.
   * @param string|\Stringable $summary
   *   What was found.
   * @param string|\Stringable $remedy
   *   What to do about it, empty when nothing is needed.
   * @param string $evidence
   *   The concrete value observed. Never translated: it is the literal value
   *   read from the site, and translating a class name or a setting would
   *   make it impossible to search for.
   */
  public function __construct(
    public readonly string $id,
    public readonly string $severity,
    public readonly string|\Stringable $title,
    public readonly string|\Stringable $summary,
    public readonly string|\Stringable $remedy = '',
    public readonly string $evidence = '',
  ) {}

  /**
   * Returns the finding as a plain array.
   *
   * @return array
   *   The finding, for JSON output and storage.
   */
  public function toArray(): array {
    return [
      'id' => $this->id,
      'severity' => $this->severity,
      'title' => (string) $this->title,
      'summary' => (string) $this->summary,
      'remedy' => (string) $this->remedy,
      'evidence' => $this->evidence,
    ];
  }

}
