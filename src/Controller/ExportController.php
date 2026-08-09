<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\cache_lens\Report\Exporter;
use Drupal\cache_lens\Report\RouteAggregator;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Serves the measurements as a downloadable JSON document.
 *
 * Kept apart from the report controller because it renders nothing: it is a
 * file, and mixing a file response into a page controller tends to end with
 * someone attaching a render array to it.
 */
final class ExportController extends ControllerBase {

  /**
   * Constructs an ExportController.
   *
   * @param \Drupal\cache_lens\Report\Exporter $exporter
   *   Builds the export document.
   */
  public function __construct(private readonly Exporter $exporter) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get('cache_lens.exporter'));
  }

  /**
   * Exports every stored sample.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request, which may ask for the per-operation detail.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The download.
   */
  public function all(Request $request): JsonResponse {
    $withOperations = $request->query->get('detail') === 'full';

    return $this->download(
      $this->exporter->exportAll(RouteAggregator::DEFAULT_WINDOW, $withOperations),
      'cache-lens-' . date('Ymd-His') . '.json',
    );
  }

  /**
   * Exports one request.
   *
   * @param string $sample
   *   The sample identifier.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The download.
   */
  public function one(string $sample): JsonResponse {
    $document = $this->exporter->exportOne($sample);
    if ($document === NULL) {
      throw new NotFoundHttpException();
    }

    return $this->download($document, 'cache-lens-request-' . $sample . '.json');
  }

  /**
   * Builds the file response.
   *
   * @param array $document
   *   The export document.
   * @param string $filename
   *   The suggested file name.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The download.
   */
  private function download(array $document, string $filename): JsonResponse {
    // Pretty printed on purpose: an export that a person can skim before
    // handing it to something else is worth the extra bytes, and these files
    // are read far more often than they are stored.
    $response = new JsonResponse(
      $document,
      Response::HTTP_OK,
      [],
      FALSE,
    );
    $response->setEncodingOptions(JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');

    // Diagnostics about one moment in time; caching them would be a bug.
    $response->setPrivate();
    $response->headers->addCacheControlDirective('no-store');

    return $response;
  }

}
