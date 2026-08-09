<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Kernel;

use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests the two addresses the measurements can be downloaded from.
 *
 * The export is a file rather than a page, and it is a file about real traffic:
 * it carries cache IDs and request paths. Two things therefore have to hold on
 * both routes, and neither is visible from the controller on its own.
 *
 * It has to arrive as a download rather than as something a browser renders, so
 * that handing it to a script or a language model is the obvious thing to do
 * with it. And it has to be behind the same permission as the interface, or the
 * report would be restricted while the file containing everything in it was
 * not.
 *
 * The requests go through the real HTTP kernel for that second reason: access
 * is enforced by the router from the route definition, so a test that called
 * the controller directly would pass on a route with no requirements at all.
 *
 * @group cache_lens
 */
#[RunTestsInSeparateProcesses]
final class ExportRouteTest extends CacheLensKernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'cache_lens'];

  /**
   * The address of the whole-set export.
   */
  private const ALL = '/admin/reports/cache-lens/export';

  /**
   * The identifier of the stored sample the tests download.
   */
  private const SAMPLE_ID = 'sample-under-test';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user']);

    $this->container->get('cache_lens.storage')->save([
      'id' => self::SAMPLE_ID,
      'time' => 1700000000.0,
      'path' => '/node/1',
      'route' => 'entity.node.canonical',
      'method' => 'GET',
      'status' => 200,
      'wall_ms' => 90.0,
      'cache_ms' => 5.0,
      'totals' => ['round_trips' => 12, 'remote' => 12, 'ops' => 12],
      'operations' => [],
      'lookups' => [],
    ]);
  }

  /**
   * The whole set downloads as JSON, with its field guide inside it.
   */
  public function testTheWholeSetDownloadsAsJson(): void {
    $this->setUpCurrentUser(permissions: ['view cache lens reports']);

    $response = $this->request(self::ALL);

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $this->assertStringStartsWith('application/json', (string) $response->headers->get('Content-Type'));
    $this->assertStringStartsWith('attachment', (string) $response->headers->get('Content-Disposition'));

    $document = json_decode((string) $response->getContent(), TRUE);

    $this->assertIsArray($document);
    // The guide is the reason the file is worth handing to anything, so its
    // absence is a failure of the route rather than a detail of the exporter.
    $this->assertArrayHasKey('how_to_read_this', $document);
    $this->assertSame(self::SAMPLE_ID, $document['samples'][0]['id']);
  }

  /**
   * One request downloads as JSON from its own address.
   */
  public function testOneRequestDownloadsAsJson(): void {
    $this->setUpCurrentUser(permissions: ['view cache lens reports']);

    $response = $this->request($this->sampleUrl());

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $this->assertStringStartsWith('application/json', (string) $response->headers->get('Content-Type'));
    $this->assertStringStartsWith('attachment', (string) $response->headers->get('Content-Disposition'));

    $document = json_decode((string) $response->getContent(), TRUE);

    $this->assertIsArray($document);
    $this->assertCount(1, $document['samples']);
    $this->assertSame(self::SAMPLE_ID, $document['samples'][0]['id']);
  }

  /**
   * The file names itself after what it contains, not after the route.
   *
   * Anyone diagnosing a site ends up with several of these in one directory,
   * and a folder full of identically named downloads is a folder of files
   * nobody can tell apart.
   */
  public function testTheDownloadIsNamed(): void {
    $this->setUpCurrentUser(permissions: ['view cache lens reports']);

    $disposition = (string) $this->request($this->sampleUrl())
      ->headers->get('Content-Disposition');

    $this->assertStringContainsString('cache-lens-request-' . self::SAMPLE_ID . '.json', $disposition);
  }

  /**
   * Without the reporting permission the whole set is refused.
   */
  public function testTheWholeSetNeedsThePermission(): void {
    $this->setUpCurrentUser();

    $this->assertSame(Response::HTTP_FORBIDDEN, $this->request(self::ALL)->getStatusCode());
  }

  /**
   * Without the reporting permission one request is refused too.
   */
  public function testOneRequestNeedsThePermission(): void {
    $this->setUpCurrentUser();

    $this->assertSame(
      Response::HTTP_FORBIDDEN,
      $this->request($this->sampleUrl())->getStatusCode(),
    );
  }

  /**
   * A sample that is no longer stored is a missing file, not an empty one.
   */
  public function testAnUnknownRequestIsNotFound(): void {
    $this->setUpCurrentUser(permissions: ['view cache lens reports']);

    $response = $this->request('/admin/reports/cache-lens/sample/gone/export');

    $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
  }

  /**
   * Returns the address of the stored sample's own export.
   *
   * @return string
   *   The path.
   */
  private function sampleUrl(): string {
    return '/admin/reports/cache-lens/sample/' . self::SAMPLE_ID . '/export';
  }

  /**
   * Sends one request through the real HTTP kernel.
   *
   * @param string $path
   *   The path to request.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The response, prepared as it would be before being sent.
   */
  private function request(string $path): Response {
    $request = Request::create($path);

    $response = $this->container->get('http_kernel')->handle($request);
    $response->prepare($request);

    return $response;
  }

}
