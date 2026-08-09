<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\cache_lens\Storage\ApcuSampleStorage;
use Drupal\cache_lens\Storage\FileSampleStorage;
use Drupal\cache_lens\Storage\SampleStorageInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the storages that really hold samples on a running site.
 *
 * Both were previously exercised only through an in-memory double, which is
 * the one implementation that cannot fail the way the real ones can: it never
 * serialises, never shares a directory with another process, and never has to
 * decide which sample to discard. The bug that motivated this class is exactly
 * that kind — file storage pruned by filemtime(), whose resolution is one
 * second, so every sample written within the same second tied and the deletion
 * fell back to alphabetical order on random identifiers. It deleted the newest
 * samples and kept the oldest, in a report whose promise is "newest first".
 *
 * @group cache_lens
 */
#[RunTestsInSeparateProcesses]
final class SampleStorageTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['cache_lens'];

  /**
   * The directory used by file storage.
   */
  private string $directory;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // A real path, not a stream wrapper: glob() does not traverse those,
    // which is the same reason the storage documents a real directory.
    $this->directory = sys_get_temp_dir() . '/cache-lens-test-' . bin2hex(random_bytes(4));
  }

  /**
   * Pruning keeps the newest samples, whatever second they were written in.
   *
   * Written without pausing between saves, so every sample lands in the same
   * second, and with identifiers whose alphabetical order is the reverse of
   * their chronological one. Any implementation that leans on the file system
   * clock, or on the order the directory happens to list, fails here.
   *
   * @dataProvider providerStorages
   */
  public function testPruningDiscardsTheOldestSamples(string $type): void {
    $storage = $this->storage($type, capacity: 3);
    $this->assertTrue($storage->isAvailable(), 'The storage under test is usable here.');

    // Five samples, oldest first. The identifiers descend alphabetically while
    // the times ascend, so the two orders disagree on every pair.
    $ids = ['0000000000005ff', '0000000000004ee', '0000000000003dd', '0000000000002cc', '0000000000001bb'];
    foreach ($ids as $index => $id) {
      $storage->save($this->sample($id, 1700000000.0 + $index));
    }

    $kept = array_column($storage->listSummaries(10), 'id');

    // The three newest are the last three saved, whatever their names say.
    $this->assertSame(
      ['0000000000001bb', '0000000000002cc', '0000000000003dd'],
      $kept,
      'Pruning kept the newest samples and listed them newest first.',
    );
  }

  /**
   * Everything stored comes back the way it went in.
   *
   * @dataProvider providerStorages
   */
  public function testStoredSamplesComeBackIntact(string $type): void {
    $storage = $this->storage($type);

    $sample = array_merge($this->sample('0000000000000aa', 1700000000.0), [
      'totals' => ['round_trips' => 42, 'remote' => 40, 'hit_rate' => 91],
      'operations' => [['bin' => 'render', 'op' => 'get']],
      'hot_lookups' => [['keys' => 'block:x', 'count' => 2]],
    ]);
    $storage->save($sample);

    $loaded = $storage->load('0000000000000aa');

    $this->assertNotNull($loaded);
    $this->assertSame(42, $loaded['totals']['round_trips']);
    $this->assertSame('/node/1', $loaded['path']);
    // The detail is what load() is for, so it has to survive.
    $this->assertSame($sample['operations'], $loaded['operations']);
  }

  /**
   * A summary is the sample without the parts that make it enormous.
   *
   * The interface lists summaries on every page load, and the operation list
   * of a busy request is by far the largest thing in a sample.
   *
   * @dataProvider providerStorages
   */
  public function testSummariesLeaveOutTheBulkyDetail(string $type): void {
    $storage = $this->storage($type);
    $storage->save(array_merge($this->sample('0000000000000aa', 1700000000.0), [
      'operations' => [['bin' => 'render']],
      'lookups' => [['bin' => 'render']],
      'hot_lookups' => [['keys' => 'x']],
      'contexts' => [['context' => 'theme']],
    ]));

    $summary = $storage->listSummaries(10)[0];

    $this->assertArrayNotHasKey('operations', $summary);
    $this->assertArrayNotHasKey('lookups', $summary);
    $this->assertArrayHasKey('path', $summary);
  }

  /**
   * A missing or malformed identifier produces nothing, never a warning.
   *
   * @dataProvider providerStorages
   */
  public function testUnknownSamplesAreSimplyAbsent(string $type): void {
    $storage = $this->storage($type);

    $this->assertNull($storage->load('0000000000000aa'));
    // A traversal attempt is a missing sample, not a file read.
    $this->assertNull($storage->load('../../../etc/passwd'));
    $this->assertSame([], $storage->listSummaries(10));
  }

  /**
   * A sample without a usable identifier is refused rather than stored oddly.
   *
   * @dataProvider providerStorages
   */
  public function testSamplesWithoutAnIdentifierAreNotStored(string $type): void {
    $storage = $this->storage($type);

    $storage->save(['path' => '/node/1', 'time' => 1700000000.0]);
    $storage->save(['id' => '../escape', 'path' => '/node/1', 'time' => 1700000000.0]);

    $this->assertSame([], $storage->listSummaries(10));
  }

  /**
   * Clearing removes everything, and leaves the storage usable afterwards.
   *
   * @dataProvider providerStorages
   */
  public function testClearingRemovesEverySample(string $type): void {
    $storage = $this->storage($type);
    foreach (['0000000000000aa', '0000000000000bb'] as $index => $id) {
      $storage->save($this->sample($id, 1700000000.0 + $index));
    }
    $this->assertCount(2, $storage->listSummaries(10));

    $storage->clear();

    $this->assertSame([], $storage->listSummaries(10));
    $this->assertNull($storage->load('0000000000000aa'));

    // Still usable: clearing is not uninstalling.
    $storage->save($this->sample('0000000000000cc', 1700000001.0));
    $this->assertCount(1, $storage->listSummaries(10));
  }

  /**
   * The limit is honoured and the newest are the ones that survive it.
   *
   * @dataProvider providerStorages
   */
  public function testListingLimitKeepsTheNewest(string $type): void {
    $storage = $this->storage($type, capacity: 50);
    foreach (range(0, 9) as $index) {
      $storage->save($this->sample(sprintf('00000000000%04d', 9 - $index), 1700000000.0 + $index));
    }

    $listed = $storage->listSummaries(3);

    $this->assertCount(3, $listed);
    $this->assertSame(
      [1700000009.0, 1700000008.0, 1700000007.0],
      array_map('floatval', array_column($listed, 'time')),
    );
  }

  /**
   * Provides each storage a site can really be configured to use.
   *
   * @return array<string, array{0: string}>
   *   Test cases, each a storage type.
   */
  public static function providerStorages(): array {
    return [
      'file storage' => ['file'],
      'APCu storage' => ['apcu'],
    ];
  }

  /**
   * Builds one storage, skipping the case when its extension is absent.
   *
   * @param string $type
   *   Either "file" or "apcu".
   * @param int $capacity
   *   How many samples it may keep.
   *
   * @return \Drupal\cache_lens\Storage\SampleStorageInterface
   *   The storage under test.
   */
  private function storage(string $type, int $capacity = 100): SampleStorageInterface {
    if ($type === 'apcu') {
      if (!\function_exists('apcu_enabled') || !apcu_enabled()) {
        $this->markTestSkipped('APCu is not enabled for the command line.');
      }
      // Its own prefix per test, so parallel runs cannot see each other.
      apcu_clear_cache();
      return new ApcuSampleStorage($capacity, 3600);
    }

    return new FileSampleStorage($this->directory . '/' . $capacity, $capacity);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach (glob($this->directory . '/*/*') ?: [] as $file) {
      @unlink($file);
    }
    foreach (glob($this->directory . '/*') ?: [] as $dir) {
      @rmdir($dir);
    }
    @rmdir($this->directory);
    parent::tearDown();
  }

  /**
   * Builds the smallest thing the storages accept as a sample.
   *
   * @param string $id
   *   The sample identifier.
   * @param float $time
   *   When the request was taken.
   *
   * @return array
   *   A sample.
   */
  private function sample(string $id, float $time): array {
    return [
      'id' => $id,
      'time' => $time,
      'path' => '/node/1',
      'route' => 'entity.node.canonical',
      'cache_ms' => 12.5,
      'wall_ms' => 90.0,
      'totals' => ['round_trips' => 10],
    ];
  }

}
