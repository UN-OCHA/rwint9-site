<?php

declare(strict_types=1);

namespace Drupal\Tests\reliefweb_ai\Unit;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Database\Connection;
use Drupal\reliefweb_ai\Enum\ContentFormatTermKey;
use Drupal\reliefweb_ai\Service\ReportSourceFormatHistory;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests source content-format history thresholds.
 */
#[CoversClass(ReportSourceFormatHistory::class)]
#[Group('reliefweb_ai')]
class ReportSourceFormatHistoryTest extends UnitTestCase {

  /**
   * Dominant format when sample and share thresholds are met.
   */
  public function testResolveDominantFormatHit(): void {
    $history = $this->buildHistory();
    $result = $history->resolveDominantFormat([
      ContentFormatTermKey::SituationReport->value => 8,
      ContentFormatTermKey::NewsAndPressRelease->value => 2,
    ], 10, 0.7);

    $this->assertNotNull($result);
    $this->assertSame(ContentFormatTermKey::SituationReport, $result->termKey);
    $this->assertSame(10, $result->sampleSize);
    $this->assertEqualsWithDelta(0.8, $result->share, 0.0001);
  }

  /**
   * Below min sample returns NULL.
   */
  public function testResolveDominantFormatBelowMinSample(): void {
    $history = $this->buildHistory();
    $result = $history->resolveDominantFormat([
      ContentFormatTermKey::NewsAndPressRelease->value => 9,
    ], 10, 0.7);

    $this->assertNull($result);
  }

  /**
   * Below min share returns NULL even with enough samples.
   */
  public function testResolveDominantFormatBelowMinShare(): void {
    $history = $this->buildHistory();
    $result = $history->resolveDominantFormat([
      ContentFormatTermKey::SituationReport->value => 6,
      ContentFormatTermKey::NewsAndPressRelease->value => 4,
    ], 10, 0.7);

    $this->assertNull($result);
  }

  /**
   * Exact share threshold is inclusive.
   */
  public function testResolveDominantFormatExactShareThreshold(): void {
    $history = $this->buildHistory();
    $result = $history->resolveDominantFormat([
      ContentFormatTermKey::Analysis->value => 7,
      ContentFormatTermKey::Other->value => 3,
    ], 10, 0.7);

    $this->assertNotNull($result);
    $this->assertSame(ContentFormatTermKey::Analysis, $result->termKey);
    $this->assertEqualsWithDelta(0.7, $result->share, 0.0001);
  }

  /**
   * Empty counts return NULL.
   */
  public function testResolveDominantFormatEmpty(): void {
    $history = $this->buildHistory();
    $this->assertNull($history->resolveDominantFormat([], 10, 0.7));
  }

  /**
   * Cache IDs include sample mode so all/with_file do not collide.
   */
  public function testBuildCacheIdIncludesSampleMode(): void {
    $this->assertSame(
      'reliefweb_ai:source_format_history:with_file:42',
      ReportSourceFormatHistory::buildCacheId(42),
    );
    $this->assertSame(
      'reliefweb_ai:source_format_history:all:42',
      ReportSourceFormatHistory::buildCacheId(42, ReportSourceFormatHistory::SAMPLE_ALL),
    );
    $this->assertSame(
      ReportSourceFormatHistory::SAMPLE_WITH_FILE,
      ReportSourceFormatHistory::normalizeSampleMode('weird'),
    );
  }

  /**
   * Build a history service with mocked dependencies.
   *
   * @return \Drupal\reliefweb_ai\Service\ReportSourceFormatHistory
   *   Service under test.
   */
  private function buildHistory(): ReportSourceFormatHistory {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturn([
      'lookback_years' => 3,
      'min_sample' => 10,
      'min_share' => 0.7,
      'sample' => 'with_file',
    ]);

    $config_factory = $this->createMock(ConfigFactoryInterface::class);
    $config_factory->method('get')->willReturn($config);

    return new ReportSourceFormatHistory(
      $this->createMock(Connection::class),
      $config_factory,
      $this->createMock(CacheBackendInterface::class),
    );
  }

}
