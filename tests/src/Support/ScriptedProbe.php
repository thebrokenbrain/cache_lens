<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Support;

use Drupal\cache_lens\Verify\VerificationProbeInterface;

/**
 * A verification probe that hands out readings written in advance.
 *
 * The point of the real probe is that its readings come from somewhere the
 * module cannot influence, which is exactly what a test cannot have: a live
 * Redis would make the arithmetic under test depend on whatever else happened
 * to talk to that server while the suite was running, and the assertions would
 * be about the neighbourhood rather than about the subtraction. So the server
 * is scripted instead, and what is asserted is the only thing the recorder
 * actually does with a reading: subtract the opening one from the closing one
 * and take the probe's own traffic back out.
 *
 * It also counts its calls, because when the reading is taken matters as much
 * as what it says. The recorder must wait for a connection to exist, must not
 * take a second opening reading on every bin that registers after the first,
 * and must not keep asking a server that has already refused to answer.
 */
final class ScriptedProbe implements VerificationProbeInterface {

  /**
   * The readings still to be handed out, in order.
   *
   * @var array<int, array|null>
   */
  private array $readings;

  /**
   * How many times a reading was asked for.
   */
  private int $calls = 0;

  /**
   * Constructs a ScriptedProbe.
   *
   * @param array<int, array|null> $readings
   *   The readings to return, in call order. A NULL entry is a server that
   *   could not answer.
   * @param string $server
   *   The name the reading is reported under.
   */
  public function __construct(array $readings, private readonly string $server = 'Redis') {
    $this->readings = array_values($readings);
  }

  /**
   * Builds one reading in the shape the real probe produces.
   *
   * The total is summed from the per command counters rather than passed in
   * separately, because on a real server it is: a reading whose total
   * disagreed with its own breakdown could never occur, and a test built on
   * one would prove nothing about the code that reads both.
   *
   * @param array<string, int> $byCommand
   *   The server's cumulative call counter per command name.
   * @param int $clients
   *   How many clients were connected when the reading was taken.
   * @param int $bytesIn
   *   The server's cumulative count of bytes received from clients.
   * @param int $bytesOut
   *   The server's cumulative count of bytes sent to clients.
   *
   * @return array
   *   The reading.
   */
  public static function reading(array $byCommand, int $clients = 1, int $bytesIn = 0, int $bytesOut = 0): array {
    return [
      'commands' => array_sum($byCommand),
      'by_command' => $byCommand,
      'clients' => $clients,
      'bytes_in' => $bytesIn,
      'bytes_out' => $bytesOut,
    ];
  }

  /**
   * Returns how many readings were asked for.
   *
   * @return int
   *   The number of snapshot() calls.
   */
  public function getCallCount(): int {
    return $this->calls;
  }

  /**
   * {@inheritdoc}
   */
  public function isAvailable(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function describe(): string {
    return $this->server;
  }

  /**
   * {@inheritdoc}
   */
  public function snapshot(): ?array {
    $this->calls++;

    // A probe asked for more readings than the script holds answers NULL, the
    // same as a server that stopped answering. Throwing here would turn "the
    // recorder asked once too often" into a stack trace, when it is precisely
    // what the call count is asserted on.
    return array_shift($this->readings);
  }

}
