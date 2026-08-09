<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Verify;

use Drupal\redis\ClientFactory;

/**
 * Asks Redis how many commands it actually executed.
 *
 * Redis keeps per-command counters for the whole server, so the difference
 * between two readings is the traffic of everything that talked to it in
 * between, not only this request. That is a real limitation and the reason the
 * reading also records how many clients were connected: with one client the
 * difference is this request and nothing else, which is exactly the situation
 * you are in when you are deliberately profiling. With several, the figure is
 * an upper bound and the report says so rather than quietly presenting it as
 * fact.
 *
 * Per-connection counters would remove the caveat, but CLIENT INFO does not
 * carry them on every Redis build, so relying on them would make the check
 * work on some servers and silently vanish on others.
 */
final class RedisCommandProbe implements VerificationProbeInterface {

  /**
   * {@inheritdoc}
   */
  public function isAvailable(): bool {
    // Asking the factory for a client would open a connection on a request
    // that may never need one, so the probe only works once something else
    // has already connected.
    return class_exists(ClientFactory::class) && ClientFactory::hasClient();
  }

  /**
   * {@inheritdoc}
   */
  public function describe(): string {
    return 'Redis';
  }

  /**
   * {@inheritdoc}
   */
  public function snapshot(): ?array {
    if (!$this->isAvailable()) {
      return NULL;
    }

    try {
      $client = ClientFactory::getClient();
      if (!is_object($client) || !method_exists($client, 'info')) {
        return NULL;
      }

      $stats = $client->info('commandstats');
      $clients = $client->info('clients');
      // Bytes are the other half of what a cache costs. Round trips say how
      // many times the page waited; bytes say how much each wait carried, and
      // they are the only figure that moves when payload compression is turned
      // on — which is exactly the change round trips cannot evaluate.
      $traffic = $client->info('stats');
      if (!is_array($stats)) {
        return NULL;
      }

      $total = 0;
      $byCommand = [];
      foreach ($stats as $key => $value) {
        if (!str_starts_with((string) $key, 'cmdstat_')) {
          continue;
        }
        $calls = $this->readCalls($value);
        if ($calls === NULL) {
          continue;
        }
        $name = substr((string) $key, strlen('cmdstat_'));
        $byCommand[$name] = $calls;
        $total += $calls;
      }

      return [
        'commands' => $total,
        'by_command' => $byCommand,
        'clients' => (int) ($clients['connected_clients'] ?? 0),
        // Named from the server's point of view: what it received from clients
        // and what it sent back to them.
        'bytes_in' => is_array($traffic) ? (int) ($traffic['total_net_input_bytes'] ?? 0) : 0,
        'bytes_out' => is_array($traffic) ? (int) ($traffic['total_net_output_bytes'] ?? 0) : 0,
      ];
    }
    catch (\Throwable) {
      // A verification that breaks the request would defeat its own purpose.
      return NULL;
    }
  }

  /**
   * Extracts the call count from one commandstats entry.
   *
   * The client returns the entry either already parsed into an array or as
   * the raw "calls=12,usec=34,..." string, depending on its version.
   *
   * @param mixed $value
   *   The entry as phpredis returned it.
   *
   * @return int|null
   *   The number of calls, or NULL when the entry cannot be read.
   */
  private function readCalls(mixed $value): ?int {
    if (is_array($value)) {
      return isset($value['calls']) ? (int) $value['calls'] : NULL;
    }

    if (is_string($value) && preg_match('/calls=(\d+)/', $value, $matches) === 1) {
      return (int) $matches[1];
    }

    return NULL;
  }

}
