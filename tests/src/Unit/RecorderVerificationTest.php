<?php

declare(strict_types=1);

namespace Drupal\Tests\cache_lens\Unit;

use Drupal\Core\Cache\ApcuBackend;
use Drupal\Core\Site\Settings;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\cache_lens\Support\ScriptedProbe;
use Drupal\cache_lens\Cache\BackendProfile;
use Drupal\cache_lens\Recorder\NullRecorder;
use Drupal\cache_lens\Recorder\Recorder;
use Drupal\cache_lens\Recorder\RecorderFactory;
use Drupal\cache_lens\Recorder\RecorderInterface;
use Drupal\cache_lens\Sampler\SamplerInterface;
use Drupal\cache_lens\Verify\NullProbe;
use Drupal\cache_lens\Verify\RedisCommandProbe;
use Drupal\cache_lens\Verify\VerificationProbeInterface;

/**
 * Tests the reading the module takes from the cache server itself.
 *
 * Every round trip figure in this module is derived: an operation and a backend
 * profile produce a number, and that number is only ever as good as the table
 * it came from. The probe is the one figure that is not derived at all — it is
 * what the server says it executed — which is why it exists and why it is worth
 * testing on its own.
 *
 * Two things are asserted throughout. The arithmetic: what the server reports
 * is the difference between two readings with the probe's own traffic taken
 * back out, never an absolute counter, because Redis counts for the whole
 * server since it started. And the timing of the readings: the opening one has
 * to wait until a connection is known to exist, must not be repeated once
 * taken, and must not be retried on every bin after a server has refused to
 * answer, because the probe is paid for on every sampled request and a probe
 * that costs more than it reports is not worth having.
 *
 * @coversDefaultClass \Drupal\cache_lens\Recorder\Recorder
 * @group cache_lens
 */
final class RecorderVerificationTest extends UnitTestCase {

  /**
   * The settings in force before this test replaced them, if any.
   *
   * @var array|null
   */
  private ?array $originalSettings = NULL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    try {
      // getAll() reads through the singleton, so it can only be called once
      // something has built one.
      Settings::getInstance();
      $this->originalSettings = Settings::getAll();
    }
    catch (\BadMethodCallException) {
      $this->originalSettings = NULL;
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    // The settings singleton outlives the test that wrote to it, so a value
    // left here would silently become the environment of whatever runs next in
    // the same process.
    new Settings($this->originalSettings ?? []);

    parent::tearDown();
  }

  /**
   * What the server reports is the difference between the two readings.
   *
   * A Redis counter is cumulative for the whole server since it started, so the
   * absolute figure describes the uptime of the container rather than this
   * request. Only the difference means anything, and even that has to give back
   * the commands the closing reading itself cost.
   *
   * @covers ::registerBackend
   * @covers ::drain
   */
  public function testCommandsAreTheDifferenceBetweenTheTwoReadings(): void {
    $probe = new ScriptedProbe([
      ScriptedProbe::reading(['get' => 600, 'set' => 400, 'info' => 10]),
      ScriptedProbe::reading(['get' => 630, 'set' => 418, 'info' => 12]),
    ]);
    $recorder = new Recorder(5000, 25, $probe);
    $this->registerRemote($recorder, 'render');

    $verification = $recorder->drain()['verification'];

    $this->assertNotNull($verification);
    $this->assertSame('Redis', $verification['server']);

    // 1060 commands executed, 1010 of which were already executed when the
    // measurement began, less the two the closing reading cost to take.
    $this->assertSame(48, $verification['commands']);

    $this->assertSame(['get' => 30, 'set' => 18], $verification['by_command']);
    $this->assertSame(1, $verification['clients']);
    $this->assertTrue($verification['isolated']);

    // One reading to open the window and one to close it, and no more: the
    // probe is charged to every sampled request.
    $this->assertSame(2, $probe->getCallCount());
  }

  /**
   * The breakdown leads with the command the request spent itself on.
   *
   * @covers ::drain
   */
  public function testTheBreakdownLeadsWithTheBusiestCommand(): void {
    $probe = new ScriptedProbe([
      ScriptedProbe::reading(['get' => 100, 'del' => 100, 'mget' => 100]),
      ScriptedProbe::reading(['get' => 105, 'del' => 130, 'mget' => 118]),
    ]);
    $recorder = new Recorder(5000, 25, $probe);
    $this->registerRemote($recorder, 'render');

    $this->assertSame(
      ['del' => 30, 'mget' => 18, 'get' => 5],
      $recorder->drain()['verification']['by_command'],
    );
  }

  /**
   * The opening reading waits for a backend that has a connection to read.
   *
   * The probe cannot open a connection of its own: doing that on a request
   * which never needed one would make the measurement the reason for the very
   * traffic it is measuring. The first remote bin being wrapped is the earliest
   * moment a connection is known to exist, so that is when the window opens —
   * and a bin served from this process is not that moment.
   *
   * @covers ::registerBackend
   */
  public function testTheOpeningReadingWaitsForTheFirstRemoteBackend(): void {
    $probe = new ScriptedProbe([
      ScriptedProbe::reading(['get' => 10]),
      ScriptedProbe::reading(['get' => 12]),
    ]);
    $recorder = new Recorder(5000, 25, $probe);

    $recorder->registerBackend('bootstrap', 'l1', ApcuBackend::class, 'APCu (this process)', BackendProfile::LOCAL, FALSE);
    $this->assertSame(0, $probe->getCallCount(), 'A local bin proves nothing about a server connection.');

    $this->registerRemote($recorder, 'render');
    $this->assertSame(1, $probe->getCallCount(), 'The first remote bin opens the window.');
  }

  /**
   * The window is opened once, however many bins the site sends to the server.
   *
   * A site running Redis for everything registers a dozen bins in a row. Taking
   * a reading on each of them would cost more commands than most requests spend
   * on data, and only the first reading is the start of the window anyway.
   *
   * @covers ::registerBackend
   */
  public function testTheOpeningReadingIsTakenOnlyOnce(): void {
    $probe = new ScriptedProbe([
      ScriptedProbe::reading(['get' => 10]),
      ScriptedProbe::reading(['get' => 16]),
    ]);
    $recorder = new Recorder(5000, 25, $probe);

    foreach (['render', 'config', 'data', 'discovery', 'menu', 'entity'] as $bin) {
      $this->registerRemote($recorder, $bin);
    }

    $this->assertSame(1, $probe->getCallCount());

    // 16 executed, 10 of them before the window opened. The probe's own INFO
    // calls are removed by dropping that command from the breakdown, not by
    // subtracting a fixed allowance, and this script issues none.
    $this->assertSame(6, $recorder->drain()['verification']['commands']);
    $this->assertSame(2, $probe->getCallCount());
  }

  /**
   * A server that could not answer once is not asked again on every bin.
   *
   * The distinction between "no reading has been attempted" and "a reading was
   * attempted and failed" is the whole reason the opening reading is stored as
   * FALSE rather than left as NULL. Without it, a server that is up but refuses
   * INFO would be asked once per registered bin, and the module would produce
   * the traffic it exists to explain.
   *
   * @covers ::registerBackend
   * @covers ::drain
   */
  public function testFailedOpeningReadingIsNotRetriedOnEveryBin(): void {
    $probe = new ScriptedProbe([NULL]);
    $recorder = new Recorder(5000, 25, $probe);

    foreach (['render', 'config', 'data', 'discovery'] as $bin) {
      $this->registerRemote($recorder, $bin);
    }

    $this->assertSame(1, $probe->getCallCount());

    // And the closing reading is not taken either: without an opening one there
    // is nothing to subtract it from.
    $this->assertNull($recorder->drain()['verification']);
    $this->assertSame(1, $probe->getCallCount());
  }

  /**
   * A recorder built without a probe verifies nothing and says so.
   *
   * @covers ::drain
   */
  public function testThereIsNothingToVerifyWithoutProbe(): void {
    $recorder = new Recorder();
    $this->registerRemote($recorder, 'render');

    $this->assertNull($recorder->drain()['verification']);
  }

  /**
   * The probe used where there is no server to ask reports no verification.
   *
   * @covers ::drain
   */
  public function testTheNullProbeVerifiesNothing(): void {
    $recorder = new Recorder(5000, 25, new NullProbe());
    $this->registerRemote($recorder, 'render');

    $this->assertNull($recorder->drain()['verification']);
  }

  /**
   * A window that was opened but never closed is reported as no reading at all.
   *
   * Half a measurement is worse than none: the opening counter on its own is
   * the server's lifetime traffic, and publishing it as this request's would be
   * the exact mistake the difference exists to avoid.
   *
   * @covers ::drain
   */
  public function testFailedClosingReadingVerifiesNothing(): void {
    $probe = new ScriptedProbe([
      ScriptedProbe::reading(['get' => 600]),
      NULL,
    ]);
    $recorder = new Recorder(5000, 25, $probe);
    $this->registerRemote($recorder, 'render');

    $this->assertNull($recorder->drain()['verification']);
    $this->assertSame(2, $probe->getCallCount());
  }

  /**
   * The figure is only isolated when nothing else could have contributed to it.
   *
   * Redis counts commands for the server, not for a connection, so a second
   * connected client makes the difference an upper bound rather than a
   * measurement. The report says which of the two it is holding, and it can
   * only say "measurement" when both ends of the window saw a single client:
   * a neighbour that connected halfway through pollutes the difference just as
   * thoroughly as one that was there all along.
   *
   * @covers ::drain
   *
   * @dataProvider providerConnectedClients
   */
  public function testIsolationNeedsSingleClientAtBothEnds(int $opening, int $closing, bool $isolated): void {
    $probe = new ScriptedProbe([
      ScriptedProbe::reading(['get' => 100], $opening),
      ScriptedProbe::reading(['get' => 150], $closing),
    ]);
    $recorder = new Recorder(5000, 25, $probe);
    $this->registerRemote($recorder, 'render');

    $verification = $recorder->drain()['verification'];

    $this->assertSame($isolated, $verification['isolated']);
    $this->assertSame($closing, $verification['clients']);
  }

  /**
   * Provides client counts at both ends of the measurement window.
   *
   * @return array<string, array{int, int, bool}>
   *   The clients seen by the opening reading, by the closing reading, and
   *   whether the difference belongs to this request alone.
   */
  public static function providerConnectedClients(): array {
    return [
      'alone throughout' => [1, 1, TRUE],
      'a neighbour joined halfway' => [1, 3, FALSE],
      'a neighbour left halfway' => [3, 1, FALSE],
      'a busy shared server' => [7, 7, FALSE],
    ];
  }

  /**
   * The probe's own reading never appears as traffic the module cannot explain.
   *
   * INFO is a command like any other and Redis counts it like any other, so the
   * two commands each reading costs would otherwise be reported as work the
   * request did. A verification that reported itself would be worse than no
   * verification: it would put a permanent, unexplained floor under every
   * sample and train the reader to ignore the number.
   *
   * @covers ::drain
   */
  public function testTheProbesOwnCommandsAreNotReportedAsTraffic(): void {
    $probe = new ScriptedProbe([
      ScriptedProbe::reading(['get' => 10, 'info' => 2]),
      ScriptedProbe::reading(['get' => 11, 'info' => 4]),
    ]);
    $recorder = new Recorder(5000, 25, $probe);
    $this->registerRemote($recorder, 'render');

    $verification = $recorder->drain()['verification'];

    $this->assertArrayNotHasKey('info', $verification['by_command']);
    $this->assertSame(['get' => 1], $verification['by_command']);
    $this->assertSame(1, $verification['commands']);
  }

  /**
   * The factory builds the probe the site asked for.
   *
   * The probe is a private constructor dependency with no accessor, and on a
   * runner without a Redis connection both probes behave identically — they
   * both decline to take a reading — so behaviour cannot tell them apart. The
   * choice is still the only thing this branch of the factory does, so it is
   * read back off the object rather than left untested.
   *
   * @covers \Drupal\cache_lens\Recorder\RecorderFactory::create
   *
   * @dataProvider providerVerificationSettings
   */
  public function testTheFactoryBuildsTheProbeTheSettingsAskFor(array $settings, string $expected): void {
    new Settings(['cache_lens' => $settings]);

    $recorder = RecorderFactory::create($this->sampler(TRUE));

    $this->assertInstanceOf(Recorder::class, $recorder);
    $this->assertInstanceOf($expected, $this->probeOf($recorder));
  }

  /**
   * Provides verification settings and the probe each one asks for.
   *
   * @return array<string, array{array, string}>
   *   The value of $settings['cache_lens'] and the expected probe class.
   */
  public static function providerVerificationSettings(): array {
    return [
      // Two commands per sampled request buy the only figure in the report
      // that was not derived from a table, so a site that never expressed an
      // opinion gets them.
      'unconfigured' => [[], RedisCommandProbe::class],
      'asked for' => [['verify' => TRUE], RedisCommandProbe::class],
      'asked for in settings.php shorthand' => [['verify' => 1], RedisCommandProbe::class],
      'turned off' => [['verify' => FALSE], NullProbe::class],
      'turned off in settings.php shorthand' => [['verify' => 0], NullProbe::class],
    ];
  }

  /**
   * An unsampled request is given a recorder that has nothing to verify.
   *
   * @covers \Drupal\cache_lens\Recorder\RecorderFactory::create
   */
  public function testAnUnsampledRequestGetsNoProbeAtAll(): void {
    new Settings(['cache_lens' => ['verify' => TRUE]]);

    $this->assertInstanceOf(NullRecorder::class, RecorderFactory::create($this->sampler(FALSE)));
  }

  /**
   * The Redis probe stays quiet when there is no Redis to ask.
   *
   * This is the situation on a plain test runner and on the great majority of
   * sites: either the redis module is not installed at all, or it is installed
   * and nothing has opened a connection on this request. Asking the factory for
   * a client would open one, which on a request that never needed Redis would
   * make the measurement the cause of the traffic, so the probe declines
   * instead — and declining has to be quiet rather than fatal, because it
   * happens on every request of every site that does not run Redis.
   *
   * @covers \Drupal\cache_lens\Verify\RedisCommandProbe::isAvailable
   * @covers \Drupal\cache_lens\Verify\RedisCommandProbe::snapshot
   */
  public function testTheRedisProbeIsUnavailableWithoutConnection(): void {
    $probe = new RedisCommandProbe();

    $this->assertFalse($probe->isAvailable());
    $this->assertNull($probe->snapshot());
    $this->assertSame('Redis', $probe->describe());
  }

  /**
   * Registers one bin served by a remote backend.
   *
   * @param \Drupal\cache_lens\Recorder\Recorder $recorder
   *   The recorder under test.
   * @param string $bin
   *   The cache bin name.
   */
  private function registerRemote(Recorder $recorder, string $bin): void {
    $recorder->registerBackend($bin, '', 'Drupal\redis\Cache\PhpRedis', 'Redis (phpredis)', BackendProfile::REMOTE, FALSE);
  }

  /**
   * Builds a sampler that has already made up its mind.
   *
   * @param bool $active
   *   Whether the request is sampled.
   *
   * @return \Drupal\cache_lens\Sampler\SamplerInterface
   *   The sampling decision.
   */
  private function sampler(bool $active): SamplerInterface {
    $sampler = $this->createMock(SamplerInterface::class);
    $sampler->method('isActive')->willReturn($active);

    return $sampler;
  }

  /**
   * Reads the probe a recorder was built with.
   *
   * @param \Drupal\cache_lens\Recorder\RecorderInterface $recorder
   *   The recorder the factory produced.
   *
   * @return \Drupal\cache_lens\Verify\VerificationProbeInterface|null
   *   The probe it will take its readings from.
   */
  private function probeOf(RecorderInterface $recorder): ?VerificationProbeInterface {
    return (new \ReflectionProperty(Recorder::class, 'probe'))->getValue($recorder);
  }

}
