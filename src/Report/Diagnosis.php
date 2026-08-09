<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Report;

/**
 * A plain-language verdict on one request.
 *
 * The report used to present magnitudes and leave the reader to decide whether
 * 544 was a lot. Nobody can answer that without knowing Drupal's cache
 * internals, which is exactly what the audience of this module does not have.
 */
final class Diagnosis {

  /**
   * Something is costing real time and there is a known thing to do about it.
   */
  public const ATTENTION = 'attention';

  /**
   * Worth understanding, but not necessarily a problem.
   */
  public const WATCH = 'watch';

  /**
   * Context the reader needs before drawing any conclusion.
   */
  public const CONTEXT = 'context';

  /**
   * Nothing stands out.
   */
  public const HEALTHY = 'healthy';

  /**
   * The sample cannot be trusted.
   */
  public const UNRELIABLE = 'unreliable';

  /**
   * Constructs a Diagnosis.
   *
   * @param string $level
   *   One of the level constants.
   * @param string $id
   *   A stable machine name for the rule that fired.
   * @param string $headline
   *   One sentence answering "is this request healthy?".
   * @param string $detail
   *   The evidence, in the reader's terms.
   * @param string $action
   *   What to do next, empty when there is nothing to do.
   * @param string $route
   *   A Drupal route name to link the action to, when one applies.
   */
  public function __construct(
    public readonly string $level,
    public readonly string $id,
    public readonly string $headline,
    public readonly string $detail = '',
    public readonly string $action = '',
    public readonly string $route = '',
  ) {}

  /**
   * Returns the diagnosis as a plain array.
   *
   * @return array
   *   The diagnosis, for storage and JSON output.
   */
  public function toArray(): array {
    return [
      'level' => $this->level,
      'id' => $this->id,
      'headline' => $this->headline,
      'detail' => $this->detail,
      'action' => $this->action,
      'route' => $this->route,
    ];
  }

}
