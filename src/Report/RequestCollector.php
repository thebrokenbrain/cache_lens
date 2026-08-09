<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Report;

use Drupal\Core\DestructableInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\cache_lens\Cache\InstrumentedCacheTagsChecksum;
use Drupal\cache_lens\Recorder\RecorderInterface;
use Drupal\cache_lens\Sampler\SamplerInterface;
use Drupal\cache_lens\Storage\SampleStorageInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Closes the sample once the response is out of the door.
 *
 * The flush point matters more than it looks. Rendering is not finished when
 * the page markup is built: cache collectors write on destruction, dynamic
 * page cache writes on kernel.response, and BigPipe renders its placeholders
 * while the response is being sent. Anything that flushes earlier would report
 * a request with almost no writes on exactly the pages where the writes are
 * the story.
 *
 * Destruction runs after the response has been sent and while the container is
 * still alive, which is both late enough and safe. A shutdown function would
 * be neither: core wraps the whole shutdown callback list in a single
 * try/catch, so throwing there can abort transaction commit and lock release.
 */
final class RequestCollector implements DestructableInterface {

  /**
   * Whether the sample has already been written.
   */
  private bool $done = FALSE;

  /**
   * The HTTP status of the response, once known.
   */
  private int $status = 0;

  /**
   * Constructs a RequestCollector.
   *
   * @param \Drupal\cache_lens\Sampler\SamplerInterface $sampler
   *   The sampling decision.
   * @param \Drupal\cache_lens\Recorder\RecorderInterface $recorder
   *   The recorder holding the request buffer.
   * @param \Drupal\cache_lens\Report\SampleAnalyzer $analyzer
   *   The analyser.
   * @param \Drupal\cache_lens\Storage\SampleStorageInterface $storage
   *   Where samples are kept.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The current user.
   * @param \Drupal\Core\Routing\RouteMatchInterface $routeMatch
   *   The current route match.
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container, used to name the checksum provider without forcing it to
   *   be instantiated on requests that never touch it.
   */
  public function __construct(
    private readonly SamplerInterface $sampler,
    private readonly RecorderInterface $recorder,
    private readonly SampleAnalyzer $analyzer,
    private readonly SampleStorageInterface $storage,
    private readonly RequestStack $requestStack,
    private readonly AccountInterface $currentUser,
    private readonly RouteMatchInterface $routeMatch,
    private readonly ContainerInterface $container,
  ) {}

  /**
   * Records the status code of the response being sent.
   *
   * @param int $status
   *   The HTTP status code.
   */
  public function setStatus(int $status): void {
    $this->status = $status;
  }

  /**
   * {@inheritdoc}
   */
  public function destruct(): void {
    if ($this->done || !$this->sampler->isActive()) {
      return;
    }
    $this->done = TRUE;

    try {
      $raw = $this->recorder->drain();
      if ($raw === [] || ($raw['ops'] ?? []) === []) {
        return;
      }

      $context = $this->buildContext();
      $context['cpu_ms'] = $raw['cpu_ms'] ?? NULL;

      $this->storage->save($this->analyzer->analyze($raw, $context));
    }
    catch (\Throwable) {
      // Fail open. A lost sample is never worth a broken response.
    }
  }

  /**
   * Gathers the request metadata that goes with the buffer.
   *
   * @return array
   *   The request context for the analyser.
   */
  private function buildContext(): array {
    $request = $this->requestStack->getMainRequest();
    $started = (float) ($request?->server->get('REQUEST_TIME_FLOAT') ?? $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(TRUE));

    $version = \Drupal::VERSION;
    [$major] = explode('.', $version, 2);

    return [
      'id' => bin2hex(random_bytes(8)),
      'time' => $started,
      // The path only, never the query string: it is request data, it is not
      // needed to identify the page, and it would end up on a screen.
      'path' => $request?->getPathInfo() ?? '',
      'route' => (string) ($this->routeMatch->getRouteName() ?? ''),
      'method' => $request?->getMethod() ?? 'CLI',
      'status' => $this->status,
      'uid' => (int) $this->currentUser->id(),
      'authenticated' => $this->currentUser->isAuthenticated(),
      'core_version' => $version,
      'core_major' => (int) $major,
      'wall_ms' => (microtime(TRUE) - $started) * 1000,
      'checksum_provider' => $this->checksumProvider(),
    ];
  }

  /**
   * Names the real cache tag checksum provider.
   *
   * @return string
   *   The provider class, or an empty string when it was never built.
   */
  private function checksumProvider(): string {
    try {
      if (!$this->container->initialized('cache_tags.invalidator.checksum')) {
        return '';
      }
      $provider = $this->container->get('cache_tags.invalidator.checksum');
      return $provider instanceof InstrumentedCacheTagsChecksum
        ? $provider->getInnerClass()
        : $provider::class;
    }
    catch (\Throwable) {
      return '';
    }
  }

}
