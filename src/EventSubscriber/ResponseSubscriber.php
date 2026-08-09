<?php

declare(strict_types=1);

namespace Drupal\cache_lens\EventSubscriber;

use Drupal\cache_lens\Report\RequestCollector;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Feeds the collector the parts of the request only the kernel knows.
 */
final class ResponseSubscriber implements EventSubscriberInterface {

  /**
   * Constructs a ResponseSubscriber.
   *
   * @param \Drupal\cache_lens\Report\RequestCollector $collector
   *   The collector closing the sample.
   */
  public function __construct(private readonly RequestCollector $collector) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      // Late, so a redirect or an exception response is the one recorded.
      KernelEvents::RESPONSE => ['onResponse', -1000],
      KernelEvents::TERMINATE => ['onTerminate', -1000],
    ];
  }

  /**
   * Records the status code of the outgoing response.
   *
   * @param \Symfony\Component\HttpKernel\Event\ResponseEvent $event
   *   The response event.
   */
  public function onResponse(ResponseEvent $event): void {
    if ($event->isMainRequest()) {
      $this->collector->setStatus($event->getResponse()->getStatusCode());
    }
  }

  /**
   * Closes the sample for responses that never reach service destruction.
   *
   * @param \Symfony\Component\HttpKernel\Event\TerminateEvent $event
   *   The terminate event.
   */
  public function onTerminate(TerminateEvent $event): void {
    if ($event->isMainRequest()) {
      // The collector is idempotent, so running here as well as on destruction
      // costs nothing and covers the paths where destruction never happens.
      $this->collector->destruct();
    }
  }

}
