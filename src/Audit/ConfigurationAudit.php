<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Audit;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\ChainedFastBackend;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\cache_lens\Cache\BackendProfile;
use Drupal\cache_lens\Cache\InstrumentedBackend;
use Drupal\cache_lens\Cache\InstrumentedCacheTagsChecksum;
use Drupal\cache_lens\Sampler\SamplingState;
use Drupal\redis\ClientFactory;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Inspects how the site's cache is wired and reports what is costing time.
 *
 * Measurement tells you how many round trips a request made. This tells you
 * why, and several of the answers are one line in settings.php. It needs no
 * instrumentation and carries no risk, so it works on a site that has never
 * enabled sampling.
 */
final class ConfigurationAudit {

  use StringTranslationTrait;

  /**
   * Constructs a ConfigurationAudit.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container, used to resolve the cache bin services.
   * @param array $cacheBins
   *   Service id to bin name map, from the cache_bins parameter.
   */
  public function __construct(
    private readonly ContainerInterface $container,
    private readonly array $cacheBins,
  ) {}

  /**
   * Runs every check.
   *
   * @return \Drupal\cache_lens\Audit\AuditFinding[]
   *   The findings, most severe first.
   */
  public function run(): array {
    $inventory = $this->getBinInventory();

    $findings = array_filter([
      $this->auditTagChecksum($inventory),
      $this->auditRedisClient(),
      $this->auditRelayMemory(),
      $this->auditRedisPersistentConnections(),
      $this->auditRedisCompression(),
      $this->auditFastBackend($inventory),
      $this->auditVerification(),
      $this->auditModuleState(),
    ]);

    $order = [
      AuditFinding::CRITICAL => 0,
      AuditFinding::WARNING => 1,
      AuditFinding::INFO => 2,
      AuditFinding::OK => 3,
    ];
    usort($findings, static fn (AuditFinding $a, AuditFinding $b): int => $order[$a->severity] <=> $order[$b->severity]);

    return $findings;
  }

  /**
   * Describes every cache bin and the backend actually serving it.
   *
   * @return array
   *   One entry per bin with its backend class, locality and tiers.
   */
  public function getBinInventory(): array {
    $inventory = [];

    foreach ($this->cacheBins as $serviceId => $bin) {
      $entry = [
        'bin' => (string) $bin,
        'service' => (string) $serviceId,
        'backend' => '',
        'locality' => BackendProfile::UNKNOWN,
        'chained' => FALSE,
        'l1' => '',
        'l2' => '',
        'error' => '',
      ];

      try {
        // The service id is only known at runtime, so nothing can be assumed
        // about what comes back.
        /** @var mixed $backend */
        $backend = $this->container->get((string) $serviceId);
        if ($backend instanceof InstrumentedBackend) {
          $backend = $backend->getInnerBackend();
        }
        if (!$backend instanceof CacheBackendInterface) {
          $entry['error'] = 'Not a cache backend.';
          $inventory[] = $entry;
          continue;
        }

        $entry['backend'] = $backend::class;

        if ($backend instanceof ChainedFastBackend) {
          $entry['chained'] = TRUE;
          [$consistent, $fast] = $this->readTiers($backend);
          $entry['l1'] = $fast;
          $entry['l2'] = $consistent;
          // A chained bin's cost is the cost of its consistent tier: the fast
          // tier never leaves the process.
          $entry['locality'] = BackendProfile::localityForClass($consistent);
        }
        else {
          $entry['locality'] = BackendProfile::forBackend($backend)->locality;
        }
      }
      catch (\Throwable $e) {
        $entry['error'] = $e->getMessage();
      }

      $inventory[] = $entry;
    }

    usort($inventory, static fn (array $a, array $b): int => strcmp($a['bin'], $b['bin']));

    return $inventory;
  }

  /**
   * Checks whether cache tag validation leaves for the same place as the bins.
   *
   * @param array $inventory
   *   The bin inventory.
   *
   * @return \Drupal\cache_lens\Audit\AuditFinding
   *   The finding.
   */
  private function auditTagChecksum(array $inventory): AuditFinding {
    $provider = $this->getChecksumProviderClass();
    $short = $this->shortClass($provider);

    $remote = 0;
    foreach ($inventory as $entry) {
      if ($entry['locality'] === BackendProfile::REMOTE) {
        $remote++;
      }
    }

    $usesDatabase = str_contains($provider, 'DatabaseCacheTagsChecksum');

    if ($usesDatabase && $remote > 0) {
      return new AuditFinding(
        'tag_checksum_provider',
        AuditFinding::CRITICAL,
        $this->t('Cache tag validation goes to the database'),
        $this->formatPlural(
          $remote,
          'One cache bin is served from a remote backend, but every cache entry carrying tags is validated against the database. That query happens inside the cache read being timed, so its cost is invisible and gets blamed on the cache backend.',
          '@count cache bins are served from a remote backend, but every cache entry carrying tags is validated against the database. That query happens inside the cache read being timed, so its cost is invisible and gets blamed on the cache backend.',
        ),
        $this->t('The checksum provider is a separate service and is not covered by @setting. With the redis module, add to settings.php: @line', [
          '@setting' => '$settings[\'cache\']',
          '@line' => '$settings[\'container_yamls\'][] = \'modules/contrib/redis/example.services.yml\';',
        ]),
        $provider,
      );
    }

    if ($usesDatabase) {
      return new AuditFinding(
        'tag_checksum_provider',
        AuditFinding::INFO,
        $this->t('Cache tag validation uses the database'),
        $this->t('No remote cache bins were found, so validating tags against the database is consistent with the rest of the setup.'),
        '',
        $provider,
      );
    }

    return new AuditFinding(
      'tag_checksum_provider',
      AuditFinding::OK,
      $this->t('Cache tag validation matches the cache backend'),
      $this->t('Checksums are handled by @class rather than the database.', ['@class' => $short]),
      '',
      $provider,
    );
  }

  /**
   * Checks which Redis client library is really in use.
   *
   * @return \Drupal\cache_lens\Audit\AuditFinding|null
   *   The finding, or NULL when the redis module is absent.
   */
  private function auditRedisClient(): ?AuditFinding {
    if (!class_exists('\Drupal\redis\ClientFactory')) {
      return NULL;
    }

    $connection = (array) Settings::get('redis.connection', []);
    $explicit = (string) ($connection['interface'] ?? '');
    $predis = class_exists('\Predis\Client');
    $phpRedis = class_exists('\Redis');

    if ($explicit !== '') {
      return new AuditFinding(
        'redis_client',
        AuditFinding::OK,
        $this->t('Redis client is chosen explicitly'),
        $this->t('The @client client is selected in settings.php, so the choice cannot drift with the contents of vendor/.', ['@client' => $explicit]),
        '',
        $explicit,
      );
    }

    if ($predis) {
      return new AuditFinding(
        'redis_client',
        AuditFinding::WARNING,
        $this->t('Redis falls back to Predis'),
        $this->t('No client is declared in settings.php. The redis module prefers Predis whenever it can be autoloaded, even when the phpredis C extension is installed, so the client in use is an accident of what is in vendor/ rather than a decision. The two are not simply better and worse. Predis parses the Redis protocol in PHP userland and costs more CPU per command, but it is the only one of the clients whose backend uses a real pipeline, so a multiple read or a write is one round trip where phpredis pays one per command. On a cache in the same machine the CPU dominates and phpredis wins; when the cache is a network hop away, and more so across availability zones, the round trips dominate and the answer can reverse.'),
        $this->t('Declare the client you mean, so it cannot change under you. For phpredis: @line', [
          '@line' => '$settings[\'redis.connection\'][\'interface\'] = \'PhpRedis\';',
        ]),
        $phpRedis ? 'Predis and phpredis both available' : 'Predis available',
      );
    }

    return new AuditFinding(
      'redis_client',
      AuditFinding::WARNING,
      $this->t('Redis client is chosen implicitly'),
      $this->t('No client is declared in settings.php, so the redis module picks one by probing what happens to be autoloadable. Installing Predis later would silently change the client.'),
      $this->t('Add to settings.php: @line', [
        '@line' => '$settings[\'redis.connection\'][\'interface\'] = \'PhpRedis\';',
      ]),
      $phpRedis ? 'phpredis available' : 'no client detected',
    );
  }

  /**
   * Reports which bins Relay keeps in the process's own memory.
   *
   * Relay is the only supported client that can answer a read without leaving
   * the process, and which bins it does that for is a setting. On a cache one
   * network hop away that setting is worth more than almost anything else on
   * this page, and it is invisible unless something says so.
   *
   * @return \Drupal\cache_lens\Audit\AuditFinding|null
   *   The finding, or NULL when Relay is not the client in use.
   */
  private function auditRelayMemory(): ?AuditFinding {
    $connection = (array) Settings::get('redis.connection', []);
    if (strtolower((string) ($connection['interface'] ?? '')) !== 'relay') {
      return NULL;
    }

    if (!\extension_loaded('relay')) {
      return new AuditFinding(
        'relay_memory',
        AuditFinding::CRITICAL,
        $this->t('Relay is configured but the extension is missing'),
        $this->t('settings.php selects the Relay client, but the extension is not loaded in this process, so the redis module cannot use it.'),
        $this->t('Install the Relay extension, or select another client with @line', [
          '@line' => '$settings[\'redis.connection\'][\'interface\'] = \'PhpRedis\';',
        ]),
        'relay not loaded',
      );
    }

    // The default is the redis module's own, and it is a good one: the bins
    // that are read constantly and written rarely.
    $bins = (array) Settings::get('redis_relay_memory_bins', ['container', 'bootstrap', 'config', 'discovery']);
    // Not t('none'): a bare word carries no context for a translator, and the
    // two branches below already say what an empty list means.
    $names = implode(', ', array_map('strval', $bins));
    $maxMemory = (string) \ini_get('relay.maxmemory');

    if ($bins === [] || $maxMemory === '0') {
      return new AuditFinding(
        'relay_memory',
        AuditFinding::WARNING,
        $this->t('Relay is being used as a plain client'),
        $this->t("Relay keeps no bin in this process's memory, so every read crosses the network exactly as it would with any other client, while still costing what Relay costs."),
        $this->t('Set relay.maxmemory in php.ini and list the bins worth caching in @line', [
          '@line' => '$settings[\'redis_relay_memory_bins\']',
        ]),
        sprintf('relay.maxmemory = %s, bins = %s', $maxMemory ?: 'unset', $names ?: 'none'),
      );
    }

    return new AuditFinding(
      'relay_memory',
      AuditFinding::OK,
      $this->t('Relay answers some reads without leaving the process'),
      $this->t("These bins are kept in this process's own memory and only leave it when Redis says the data changed: @bins. Cache Lens measures those reads rather than deriving them, so a read served from memory is counted as the zero round trips it is.", [
        '@bins' => $names,
      ]),
      '',
      sprintf('relay.maxmemory = %s, bins = %s', $maxMemory ?: 'unset', $names ?: 'none'),
    );
  }

  /**
   * Checks whether the Redis connection survives between requests.
   *
   * @return \Drupal\cache_lens\Audit\AuditFinding|null
   *   The finding, or NULL when the redis module is absent.
   */
  private function auditRedisPersistentConnections(): ?AuditFinding {
    if (!class_exists('\Drupal\redis\ClientFactory')) {
      return NULL;
    }

    $connection = (array) Settings::get('redis.connection', []);
    if (!empty($connection['persistent'])) {
      return new AuditFinding(
        'redis_persistent',
        AuditFinding::OK,
        $this->t('Redis connections are persistent'),
        $this->t('The connection is reused between requests, so no TCP or TLS handshake is paid per request.'),
        '',
        'persistent = TRUE',
      );
    }

    return new AuditFinding(
      'redis_persistent',
      AuditFinding::WARNING,
      $this->t('Redis opens a new connection per request'),
      $this->t('Persistent connections are off, so every PHP request opens a fresh TCP connection to Redis. With in-transit encryption enabled, which is the norm on managed Redis, the TLS handshake is paid on top of that, before a single cache operation runs.'),
      $this->t('Add to settings.php: @line', [
        '@line' => '$settings[\'redis.connection\'][\'persistent\'] = TRUE;',
      ]),
      'persistent = FALSE',
    );
  }

  /**
   * Reports how cache payloads are compressed.
   *
   * @return \Drupal\cache_lens\Audit\AuditFinding|null
   *   The finding, or NULL when the redis module is absent.
   */
  private function auditRedisCompression(): ?AuditFinding {
    if (!class_exists('\Drupal\redis\ClientFactory')) {
      return NULL;
    }

    $threshold = (int) Settings::get('redis_compress_length', 0);
    $level = (int) Settings::get('redis_compress_level', 1);
    $codec = $this->clientCompression();

    $evidence = $threshold > 0
      ? sprintf('redis_compress_length = %d, level = %d', $threshold, $level)
      : 'redis_compress_length = 0';
    $evidence .= ', ' . ($codec === NULL
      ? 'client codec unknown'
      : sprintf('client codec = %s', $codec));

    // Compressing twice is the case worth interrupting for: the second pass
    // works on data the first one already squeezed, so it pays CPU on every
    // read and every write to save almost nothing.
    if ($threshold > 0 && $codec !== NULL && $codec !== 'none') {
      return new AuditFinding(
        'redis_compression',
        AuditFinding::WARNING,
        $this->t('Cache payloads are being compressed twice'),
        $this->t('The redis module gzips entries over @threshold bytes in PHP, and the client then compresses the result again with @codec. The second pass has almost nothing left to squeeze and costs CPU on every read and every write.', [
          '@threshold' => $threshold,
          '@codec' => strtoupper($codec),
        ]),
        $this->t('Keep one of the two. Remove @line to leave compression to the client, which does it in native code rather than in PHP.', [
          '@line' => '$settings[\'redis_compress_length\']',
        ]),
        $evidence,
      );
    }

    if ($codec !== NULL && $codec !== 'none') {
      return new AuditFinding(
        'redis_compression',
        AuditFinding::OK,
        $this->t('Cache payloads are compressed by the client'),
        $this->t('The Redis client compresses entries with @codec in native code, so the CPU cost is a fraction of doing it in PHP. This shrinks what crosses the network without changing how many times it is crossed: round trips are unaffected, and on a cache that is far away they are what the page waits for.', [
          '@codec' => strtoupper($codec),
        ]),
        '',
        $evidence,
      );
    }

    if ($threshold > 0) {
      return new AuditFinding(
        'redis_compression',
        AuditFinding::INFO,
        $this->t('Cache payloads are gzip compressed in PHP'),
        $this->t('Entries larger than @threshold bytes are compressed with gzcompress at level @level. That is PHP userland CPU on every read and write rather than a native codec. If the client extension was built with LZ4 or Zstandard, letting it do the compressing costs far less.', [
          '@threshold' => $threshold,
          '@level' => $level,
        ]),
        '',
        $evidence,
      );
    }

    return new AuditFinding(
      'redis_compression',
      AuditFinding::INFO,
      $this->t('Cache payloads are not compressed'),
      $this->t('Entries are stored uncompressed. On large render cache entries this trades network bytes for CPU, which is usually the right way round when the cache is close by and the wrong way round when it is not.'),
      '',
      $evidence,
    );
  }

  /**
   * Names the codec the Redis client itself is compressing with.
   *
   * The redis module only knows about its own gzip pass, so a site that turned
   * on the client's native compression was told its payloads were not
   * compressed at all. The client is the only thing that can be asked.
   *
   * @return string|null
   *   The codec name, "none", or NULL when no client has been built yet and
   *   asking would open a connection to find out.
   */
  private function clientCompression(): ?string {
    try {
      if (!class_exists(ClientFactory::class) || !ClientFactory::hasClient()) {
        return NULL;
      }

      $client = ClientFactory::getClient();
      if (!is_object($client) || !method_exists($client, 'getOption')) {
        return NULL;
      }

      // The client classes share these values, and any of them may be built
      // without a given codec, so the constants are read rather than assumed.
      $option = $this->clientConstant($client, 'OPT_COMPRESSION');
      if ($option === NULL) {
        return NULL;
      }

      $active = (int) $client->getOption($option);
      foreach (['LZ4', 'ZSTD', 'LZF'] as $codec) {
        if ($active === $this->clientConstant($client, 'COMPRESSION_' . $codec)) {
          return strtolower($codec);
        }
      }

      return 'none';
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * Reads a constant from whichever client class is in use.
   *
   * @param object $client
   *   The Redis client.
   * @param string $name
   *   The unqualified constant name.
   *
   * @return int|null
   *   Its value, or NULL when this client does not define it.
   */
  private function clientConstant(object $client, string $name): ?int {
    $qualified = $client::class . '::' . $name;

    return \defined($qualified) ? (int) \constant($qualified) : NULL;
  }

  /**
   * Reports on the fast tier of chained bins.
   *
   * @param array $inventory
   *   The bin inventory.
   *
   * @return \Drupal\cache_lens\Audit\AuditFinding
   *   The finding.
   */
  private function auditFastBackend(array $inventory): AuditFinding {
    $chained = array_values(array_filter($inventory, static fn (array $entry): bool => $entry['chained']));
    $apcu = \function_exists('apcu_enabled') && apcu_enabled();

    if ($chained === []) {
      return new AuditFinding(
        'chained_fast_backend',
        AuditFinding::INFO,
        $this->t('No chained bins configured'),
        $this->t('No bin uses ChainedFastBackend, so every read leaves the process even for data that never changes within a request.'),
        $apcu ? $this->t('Consider putting bootstrap, config and discovery on cache.backend.chainedfast.') : '',
        'chained bins: 0',
      );
    }

    $names = implode(', ', array_column($chained, 'bin'));

    if (!$apcu) {
      // APCu is normally left off for the command line, and its own opcode
      // cache is per process anyway, so reporting a web server problem from a
      // Drush run would be a false alarm.
      $onCli = PHP_SAPI === 'cli';

      return new AuditFinding(
        'chained_fast_backend',
        $onCli ? AuditFinding::INFO : AuditFinding::WARNING,
        $onCli
          ? $this->t('Fast tier not visible from the command line')
          : $this->t('Chained bins without a fast tier'),
        $onCli
          ? $this->formatPlural(
            count($chained),
            'One bin is chained, but APCu is not enabled for the command line, so this run cannot say whether the web processes have a fast tier. Open this report in the browser to find out.',
            '@count bins are chained, but APCu is not enabled for the command line, so this run cannot say whether the web processes have a fast tier. Open this report in the browser to find out.',
          )
          : $this->formatPlural(
            count($chained),
            'One bin is configured as chained but APCu is not enabled in this process, so there is no L1 to serve it.',
            '@count bins are configured as chained but APCu is not enabled in this process, so there is no L1 to serve them.',
          ),
        $onCli ? '' : $this->t('Enable the APCu extension in the PHP container.'),
        $names,
      );
    }

    return new AuditFinding(
      'chained_fast_backend',
      AuditFinding::OK,
      $this->t('Chained bins have a fast tier'),
      $this->formatPlural(
        count($chained),
        'One bin is chained over APCu. Sample a request to see how many reads are really served from L1: a chained bin still costs one read of its last write timestamp per request, and any write invalidates L1 for every container.',
        '@count bins are chained over APCu. Sample a request to see how many reads are really served from L1: a chained bin still costs one read of its last write timestamp per request, and any write invalidates L1 for every container.',
      ),
      '',
      $names,
    );
  }

  /**
   * Reports whether the trip counts can be checked against the server.
   *
   * @return \Drupal\cache_lens\Audit\AuditFinding|null
   *   The finding, or NULL when there is no server to ask.
   */
  private function auditVerification(): ?AuditFinding {
    if (!class_exists('\Drupal\redis\ClientFactory')) {
      return NULL;
    }

    $settings = (array) Settings::get('cache_lens', []);
    $enabled = !isset($settings['verify']) || (bool) $settings['verify'];

    if (!$enabled) {
      return new AuditFinding(
        'verification',
        AuditFinding::WARNING,
        $this->t('Trip counts are not being checked'),
        $this->t('Round trips are worked out from the operation and the backend rather than measured. Verification is off, so nothing is comparing that arithmetic against what the server reports.'),
        $this->t('Remove @line to turn the check back on. It costs six INFO commands on a sampled request that reaches a remote bin, and nothing on one that does not.', [
          '@line' => '$settings[\'cache_lens\'][\'verify\'] = FALSE;',
        ]),
        'verify = FALSE',
      );
    }

    return new AuditFinding(
      'verification',
      AuditFinding::OK,
      $this->t('Trip counts are checked against the server'),
      $this->t('Each sampled request also records how many commands Redis says it executed, so the derived figures have something independent to be wrong against. Profile with a single connected client if you want the comparison to be exact rather than an upper bound.'),
      '',
      'verify = TRUE',
    );
  }

  /**
   * Reports the module's own configuration.
   *
   * @return \Drupal\cache_lens\Audit\AuditFinding
   *   The finding.
   */
  private function auditModuleState(): AuditFinding {
    $settings = (array) Settings::get('cache_lens', []);

    if (empty($settings['enabled'])) {
      return new AuditFinding(
        'module_state',
        AuditFinding::INFO,
        $this->t('Sampling is off'),
        $this->t('Cache Lens is installed but inert: no bin is wrapped and the site behaves exactly as if the module were uninstalled. The audit above needs no sampling.'),
        $this->t('Add @line to settings.php to start collecting samples.', [
          '@line' => '$settings[\'cache_lens\'] = [\'enabled\' => TRUE, \'sample_rate\' => 1];',
        ]),
        'enabled = FALSE',
      );
    }

    $state = SamplingState::fromSettings($settings);
    $rate = (int) ($settings['sample_rate'] ?? 0);
    $evidence = sprintf('enabled = TRUE, sample_rate = %d', $rate);

    // Sampling that is on but selects nothing is the case worth warning about,
    // and the one this finding used to get exactly backwards: rounding a rate
    // of zero up to one announced that every request was measured while the
    // evidence line printed sample_rate = 0 directly underneath.
    if ($state->isMisconfigured()) {
      return new AuditFinding(
        'module_state',
        AuditFinding::WARNING,
        $this->t('Sampling is on but nothing is being measured'),
        $state->describe(),
        $this->t('Add @line to settings.php, or set a token to profile individual requests.', [
          '@line' => '$settings[\'cache_lens\'][\'sample_rate\'] = 1;',
        ]),
        $evidence,
      );
    }

    return new AuditFinding(
      'module_state',
      AuditFinding::OK,
      $state->state === SamplingState::TOKEN_ONLY
        ? $this->t('Sampling is on demand only')
        : $this->t('Sampling is on'),
      $state->state === SamplingState::EVERY
        ? $this->t('Every request is measured. Fine on a development or staging site; lower the rate in production.')
        : $state->describe(),
      '',
      $evidence,
    );
  }

  /**
   * Resolves the class of the real cache tag checksum provider.
   *
   * @return string
   *   The provider class name.
   */
  public function getChecksumProviderClass(): string {
    try {
      $provider = $this->container->get('cache_tags.invalidator.checksum');
      if ($provider instanceof InstrumentedCacheTagsChecksum) {
        return $provider->getInnerClass();
      }
      return $provider::class;
    }
    catch (\Throwable) {
      return '';
    }
  }

  /**
   * Reads the class names of a chained backend's two tiers.
   *
   * @param \Drupal\Core\Cache\ChainedFastBackend $backend
   *   The chained backend.
   *
   * @return array
   *   The consistent and fast class names, empty strings when unreadable.
   */
  private function readTiers(ChainedFastBackend $backend): array {
    try {
      $reflection = new \ReflectionObject($backend);
      $consistent = $reflection->getProperty('consistentBackend')->getValue($backend);
      $fast = $reflection->getProperty('fastBackend')->getValue($backend);

      if ($consistent instanceof InstrumentedBackend) {
        $consistent = $consistent->getInnerBackend();
      }
      if ($fast instanceof InstrumentedBackend) {
        $fast = $fast->getInnerBackend();
      }

      return [
        is_object($consistent) ? $consistent::class : '',
        is_object($fast) ? $fast::class : '',
      ];
    }
    catch (\Throwable) {
      return ['', ''];
    }
  }

  /**
   * Shortens a fully qualified class name.
   *
   * @param string $class
   *   The class name.
   *
   * @return string
   *   The last segment.
   */
  private function shortClass(string $class): string {
    $position = strrpos($class, '\\');
    return $position === FALSE ? $class : substr($class, $position + 1);
  }

}
