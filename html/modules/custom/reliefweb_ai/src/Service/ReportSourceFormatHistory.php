<?php

declare(strict_types=1);

namespace Drupal\reliefweb_ai\Service;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\reliefweb_ai\Dto\SourceFormatHistoryResult;
use Drupal\reliefweb_ai\Enum\ContentFormatTermKey;

/**
 * Aggregates a source's recent published report content-format distribution.
 */
class ReportSourceFormatHistory {

  /**
   * Cache ID prefix for per-source format history.
   */
  public const CACHE_CID_PREFIX = 'reliefweb_ai:source_format_history:';

  /**
   * Sample mode: all published reports for the source.
   */
  public const SAMPLE_ALL = 'all';

  /**
   * Sample mode: only reports that have at least one attachment.
   */
  public const SAMPLE_WITH_FILE = 'with_file';

  /**
   * Cache lifetime in seconds (~24h).
   */
  public const CACHE_TTL = 86400;

  /**
   * Constructs a ReportSourceFormatHistory.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Database connection.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   Config factory.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   Cache backend.
   */
  public function __construct(
    protected readonly Connection $database,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly CacheBackendInterface $cache,
  ) {}

  /**
   * Build the cache ID for a source and sample mode.
   *
   * @param int $source_tid
   *   Source taxonomy term ID.
   * @param string $sample
   *   Sample mode (all|with_file).
   *
   * @return string
   *   Cache ID.
   */
  public static function buildCacheId(int $source_tid, string $sample = self::SAMPLE_WITH_FILE): string {
    $sample = self::normalizeSampleMode($sample);
    return self::CACHE_CID_PREFIX . $sample . ':' . $source_tid;
  }

  /**
   * Return the dominant format when sample/share thresholds are met.
   *
   * @param int $source_tid
   *   Source taxonomy term ID (first field_source).
   * @param array<string, int> $term_ids_by_key
   *   Verified content-format term IDs keyed by ContentFormatTermKey value.
   *
   * @return \Drupal\reliefweb_ai\Dto\SourceFormatHistoryResult|null
   *   Dominant format when thresholds are met; NULL otherwise.
   */
  public function getDominantFormat(
    int $source_tid,
    array $term_ids_by_key,
  ): ?SourceFormatHistoryResult {
    if ($source_tid <= 0 || $term_ids_by_key === []) {
      return NULL;
    }

    $settings = $this->getSettings();
    $cid = self::buildCacheId($source_tid, $settings['sample']);
    $cached = $this->cache->get($cid);
    if ($cached !== FALSE && is_array($cached->data)) {
      $counts_by_key = $cached->data;
    }
    else {
      $counts_by_tid = $this->queryFormatCounts(
        $source_tid,
        $settings['lookback_years'],
        $settings['sample'],
      );
      $tid_to_key = array_flip($term_ids_by_key);
      $counts_by_key = [];
      foreach ($counts_by_tid as $tid => $count) {
        $key = $tid_to_key[$tid] ?? NULL;
        if (!is_string($key) || $key === '') {
          continue;
        }
        $counts_by_key[$key] = ($counts_by_key[$key] ?? 0) + $count;
      }
      $this->cache->set(
        $cid,
        $counts_by_key,
        time() + self::CACHE_TTL,
        ['taxonomy_term:' . $source_tid],
      );
    }

    return $this->resolveDominantFormat(
      $counts_by_key,
      $settings['min_sample'],
      $settings['min_share'],
    );
  }

  /**
   * Evaluate format-key counts against sample and share thresholds.
   *
   * @param array<string, int> $counts_by_key
   *   Counts keyed by ContentFormatTermKey value.
   * @param int $min_sample
   *   Minimum total sample size.
   * @param float $min_share
   *   Minimum share (0–1) required for the top format.
   *
   * @return \Drupal\reliefweb_ai\Dto\SourceFormatHistoryResult|null
   *   Dominant format when thresholds are met; NULL otherwise.
   */
  public function resolveDominantFormat(
    array $counts_by_key,
    int $min_sample,
    float $min_share,
  ): ?SourceFormatHistoryResult {
    $counts_by_key = array_filter(
      $counts_by_key,
      static fn(mixed $count): bool => is_int($count) && $count > 0,
    );
    if ($counts_by_key === []) {
      return NULL;
    }

    $sample_size = array_sum($counts_by_key);
    if ($sample_size < $min_sample) {
      return NULL;
    }

    arsort($counts_by_key, SORT_NUMERIC);
    $top_key = array_key_first($counts_by_key);
    if (!is_string($top_key) || $top_key === '') {
      return NULL;
    }

    $term_key = ContentFormatTermKey::tryFrom($top_key);
    if ($term_key === NULL) {
      return NULL;
    }

    $top_count = $counts_by_key[$top_key];
    $share = $top_count / $sample_size;
    if ($share < $min_share) {
      return NULL;
    }

    return new SourceFormatHistoryResult(
      termKey: $term_key,
      share: $share,
      sampleSize: $sample_size,
    );
  }

  /**
   * Query published report content-format counts for a source within lookback.
   *
   * @param int $source_tid
   *   Source taxonomy term ID.
   * @param int $lookback_years
   *   Years of history to include.
   * @param string $sample
   *   Sample mode (all|with_file).
   *
   * @return array<int, int>
   *   Counts keyed by content-format term ID.
   */
  protected function queryFormatCounts(
    int $source_tid,
    int $lookback_years,
    string $sample = self::SAMPLE_WITH_FILE,
  ): array {
    $lookback_years = max(1, $lookback_years);
    $since = strtotime('-' . $lookback_years . ' years');
    if ($since === FALSE) {
      return [];
    }

    $sample = self::normalizeSampleMode($sample);

    $query = $this->database->select('node_field_data', 'n');
    $query->addField('cf', 'field_content_format_target_id', 'format_tid');
    $query->addExpression('COUNT(DISTINCT n.nid)', 'cnt');
    $query->innerJoin(
      'node__field_source',
      'fs',
      'fs.entity_id = n.nid AND fs.deleted = 0 AND fs.delta = 0 AND fs.field_source_target_id = :source_tid',
      [':source_tid' => $source_tid],
    );
    $query->innerJoin(
      'node__field_content_format',
      'cf',
      'cf.entity_id = n.nid AND cf.deleted = 0 AND cf.delta = 0',
    );
    $query->condition('n.type', 'report');
    $query->condition('n.status', 1);
    $query->condition('n.created', $since, '>=');

    if ($sample === self::SAMPLE_WITH_FILE) {
      // EXISTS avoids double-counting reports with multiple attachments.
      $has_file = $this->database->select('node__field_file', 'ff');
      $has_file->addExpression('1');
      $has_file->where('ff.entity_id = n.nid');
      $has_file->condition('ff.deleted', 0);
      $query->exists($has_file);
    }

    $query->groupBy('cf.field_content_format_target_id');

    $rows = $query->execute()?->fetchAll() ?? [];
    $counts = [];
    foreach ($rows as $row) {
      $tid = (int) ($row->format_tid ?? 0);
      $count = (int) ($row->cnt ?? 0);
      if ($tid > 0 && $count > 0) {
        $counts[$tid] = $count;
      }
    }

    return $counts;
  }

  /**
   * Read source-history thresholds from config with defaults.
   *
   * @return array{lookback_years: int, min_sample: int, min_share: float, sample: string}
   *   Normalized settings.
   */
  protected function getSettings(): array {
    $configured = $this->configFactory
      ->get('reliefweb_ai.settings')
      ->get('content_format_detection.source_history');
    if (!is_array($configured)) {
      $configured = [];
    }

    return [
      'lookback_years' => max(1, (int) ($configured['lookback_years'] ?? 3)),
      'min_sample' => max(1, (int) ($configured['min_sample'] ?? 10)),
      'min_share' => max(0.0, min(1.0, (float) ($configured['min_share'] ?? 0.7))),
      'sample' => self::normalizeSampleMode((string) ($configured['sample'] ?? self::SAMPLE_WITH_FILE)),
    ];
  }

  /**
   * Normalize sample mode to a known value.
   *
   * @param string $sample
   *   Configured sample mode.
   *
   * @return string
   *   Either SAMPLE_ALL or SAMPLE_WITH_FILE.
   */
  public static function normalizeSampleMode(string $sample): string {
    return $sample === self::SAMPLE_ALL
      ? self::SAMPLE_ALL
      : self::SAMPLE_WITH_FILE;
  }

}
