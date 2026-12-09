<?php

/**
 * @file
 * Benchmark ReportSourceFormatHistory cold vs warm cache performance.
 *
 * Collects distinct primary sources (field_source delta 0) from recent
 * published reports, calls getDominantFormat() with configured content-format term
 * IDs, and prints per-call wall time + memory deltas plus summary stats.
 *
 * Usage (drush php:script):
 *   drush php:script scripts/data/benchmark-source-format-history.php
 *   drush php:script scripts/data/benchmark-source-format-history.php -- --limit=50
 *   drush php:script scripts/data/benchmark-source-format-history.php -- --tids=123,456 --rounds=2
 *   drush php:script scripts/data/benchmark-source-format-history.php -- --limit=30 --flush-cache --rounds=2
 *
 * Options (after --):
 *   --limit=N         Number of distinct sources from recent reports (default: 50).
 *                     Ignored when --tids is set.
 *   --tids=1,2,3      Explicit source taxonomy term IDs (comma-separated).
 *   --rounds=N        Passes over the same tids (default: 2 = cold then warm when
 *                     --flush-cache is set on round 1 only).
 *   --flush-cache     Delete per-source history cache entries before round 1.
 *
 * Lookback / min_sample / min_share / sample come from reliefweb_ai.settings
 * content_format_detection.source_history.
 */

declare(strict_types=1);

use Drupal\reliefweb_ai\Enum\ContentFormatTermKey;
use Drupal\reliefweb_ai\Service\ReportSourceFormatHistory;

$limit = 50;
$tids = [];
$rounds = 2;
$flush_cache = FALSE;

if (isset($extra) && is_array($extra)) {
  foreach ($extra as $arg) {
    if (!is_string($arg)) {
      continue;
    }
    if (str_starts_with($arg, '--limit=')) {
      $limit = max(1, (int) substr($arg, 8));
    }
    elseif (str_starts_with($arg, '--tids=')) {
      $tids = array_values(array_unique(array_filter(array_map(
        static fn(string $v): int => (int) trim($v),
        explode(',', substr($arg, 7)),
      ), static fn(int $v): bool => $v > 0)));
    }
    elseif (str_starts_with($arg, '--rounds=')) {
      $rounds = max(1, (int) substr($arg, 9));
    }
    elseif ($arg === '--flush-cache') {
      $flush_cache = TRUE;
    }
  }
}

/** @var \Drupal\Core\Database\Connection $database */
$database = \Drupal::database();
/** @var \Drupal\Core\Cache\CacheBackendInterface $cache */
$cache = \Drupal::cache('data');
/** @var \Drupal\Core\Config\ConfigFactoryInterface $config_factory */
$config_factory = \Drupal::configFactory();
/** @var \Drupal\reliefweb_ai\Service\ReportSourceFormatHistory $history */
$history = \Drupal::service('reliefweb_ai.report_source_format_history');

$term_ids_config = $config_factory
  ->get('reliefweb_ai.settings')
  ->get('content_format_detection.term_ids');
if (!is_array($term_ids_config) || $term_ids_config === []) {
  fwrite(STDERR, "content_format_detection.term_ids is empty; aborting.\n");
  return;
}

$term_ids_by_key = [];
foreach (ContentFormatTermKey::cases() as $key) {
  $tid = $term_ids_config[$key->value] ?? NULL;
  if (is_int($tid) || (is_string($tid) && ctype_digit($tid))) {
    $tid = (int) $tid;
    if ($tid > 0) {
      $term_ids_by_key[$key->value] = $tid;
    }
  }
}
if ($term_ids_by_key === []) {
  fwrite(STDERR, "No usable content format term IDs; aborting.\n");
  return;
}

$settings = $config_factory
  ->get('reliefweb_ai.settings')
  ->get('content_format_detection.source_history');
if (!is_array($settings)) {
  $settings = [];
}
$lookback_years = max(1, (int) ($settings['lookback_years'] ?? 3));
$min_sample = max(1, (int) ($settings['min_sample'] ?? 10));
$min_share = (float) ($settings['min_share'] ?? 0.7);
$sample_mode = ReportSourceFormatHistory::normalizeSampleMode(
  (string) ($settings['sample'] ?? ReportSourceFormatHistory::SAMPLE_WITH_FILE),
);

if ($tids === []) {
  $since = strtotime('-' . $lookback_years . ' years');
  if ($since === FALSE) {
    fwrite(STDERR, "Unable to compute lookback timestamp.\n");
    return;
  }

  // Distinct primary sources from recent published reports, most recent first.
  $query = $database->select('node_field_data', 'n');
  $query->addField('fs', 'field_source_target_id', 'source_tid');
  $query->addExpression('MAX(n.created)', 'last_created');
  $query->innerJoin(
    'node__field_source',
    'fs',
    'fs.entity_id = n.nid AND fs.deleted = 0 AND fs.delta = 0',
  );
  $query->condition('n.type', 'report');
  $query->condition('n.status', 1);
  $query->condition('n.created', $since, '>=');
  $query->groupBy('fs.field_source_target_id');
  $query->orderBy('last_created', 'DESC');
  $query->range(0, $limit);

  $tids = [];
  foreach ($query->execute() ?: [] as $row) {
    $tid = (int) ($row->source_tid ?? 0);
    if ($tid > 0) {
      $tids[] = $tid;
    }
  }
}

if ($tids === []) {
  fwrite(STDERR, "No source tids found.\n");
  return;
}

$term_storage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
$source_names = [];
foreach ($term_storage->loadMultiple($tids) as $term) {
  $source_names[(int) $term->id()] = (string) $term->label();
}

echo sprintf(
  "Sources: %d  rounds: %d  flush_cache: %s  lookback: %dy  min_sample: %d  min_share: %.0f%%  sample: %s\n",
  count($tids),
  $rounds,
  $flush_cache ? 'yes' : 'no',
  $lookback_years,
  $min_sample,
  $min_share * 100,
  $sample_mode,
);
echo sprintf("Term keys: %s\n\n", implode(', ', array_keys($term_ids_by_key)));

/**
 * Percentile from a sorted list of floats.
 *
 * @param list<float> $sorted
 *   Sorted ascending values.
 * @param float $p
 *   Percentile in 0–1.
 *
 * @return float
 *   Percentile value, or 0 when empty.
 */
function _rw_bench_percentile(array $sorted, float $p): float {
  $count = count($sorted);
  if ($count === 0) {
    return 0.0;
  }
  return $sorted[(int) floor(($count - 1) * $p)];
}

/**
 * Print timing summary for one round.
 *
 * @param int $round
 *   Round number (1-based).
 * @param list<float> $times_ms
 *   Per-call wall times in milliseconds.
 * @param list<int> $mem_deltas
 *   Per-call memory_get_usage(TRUE) deltas in bytes.
 * @param int $dominant_hits
 *   Count of dominant-format hits.
 * @param int $peak_bytes
 *   Peak memory observed during the round.
 */
function _rw_bench_print_summary(
  int $round,
  array $times_ms,
  array $mem_deltas,
  int $dominant_hits,
  int $peak_bytes,
): void {
  $count = count($times_ms);
  $sorted = $times_ms;
  sort($sorted);
  $total = array_sum($times_ms);
  $avg = $count > 0 ? $total / $count : 0.0;
  $mem_sorted = $mem_deltas;
  sort($mem_sorted);
  $mem_avg = $count > 0 ? array_sum($mem_deltas) / $count : 0.0;

  echo str_repeat('-', 110) . "\n";
  echo sprintf(
    "Round %d summary: calls=%d  dominant=%d (%.0f%%)\n",
    $round,
    $count,
    $dominant_hits,
    $count ? 100.0 * $dominant_hits / $count : 0.0,
  );
  echo sprintf(
    "Timing ms: total=%.2f  avg=%.2f  p50=%.2f  p95=%.2f  max=%.2f\n",
    $total,
    $avg,
    _rw_bench_percentile($sorted, 0.50),
    _rw_bench_percentile($sorted, 0.95),
    $count > 0 ? max($times_ms) : 0.0,
  );
  echo sprintf(
    "Memory delta bytes: avg=%.0f  p50=%.0f  p95=%.0f  max=%d  peak=%d (%.1f MiB)\n\n",
    $mem_avg,
    _rw_bench_percentile(array_map('floatval', $mem_sorted), 0.50),
    _rw_bench_percentile(array_map('floatval', $mem_sorted), 0.95),
    $count > 0 ? max($mem_deltas) : 0,
    $peak_bytes,
    $peak_bytes / 1048576,
  );
}

for ($round = 1; $round <= $rounds; $round++) {
  $is_cold = $flush_cache && $round === 1;
  if ($is_cold) {
    foreach ($tids as $tid) {
      $cache->delete(ReportSourceFormatHistory::buildCacheId($tid, $sample_mode));
    }
    echo "Flushed " . count($tids) . " source-history cache entries before round {$round}.\n";
  }

  echo sprintf(
    "%-6s %8s %-28s %8s %6s %8s %10s %8s  %s\n",
    'round',
    'tid',
    'source',
    'ms',
    'memKB',
    'sample',
    'mode',
    'share',
    'cache',
  );
  echo str_repeat('-', 110) . "\n";

  $times_ms = [];
  $mem_deltas = [];
  $dominant_hits = 0;
  $peak_bytes = memory_get_peak_usage(TRUE);

  foreach ($tids as $tid) {
    $cid = ReportSourceFormatHistory::buildCacheId($tid, $sample_mode);
    $had_cache = $cache->get($cid) !== FALSE;

    $mem_before = memory_get_usage(TRUE);
    $t0 = hrtime(TRUE);
    $result = $history->getDominantFormat($tid, $term_ids_by_key);
    $ms = (hrtime(TRUE) - $t0) / 1e6;
    $mem_after = memory_get_usage(TRUE);
    $mem_delta = $mem_after - $mem_before;
    $peak_bytes = max($peak_bytes, memory_get_peak_usage(TRUE));

    $times_ms[] = $ms;
    $mem_deltas[] = $mem_delta;

    $mode = '-';
    $share = '-';
    $sample = 0;
    if ($result !== NULL) {
      $dominant_hits++;
      $mode = $result->termKey->value;
      $share = sprintf('%.0f%%', $result->share * 100);
      $sample = $result->sampleSize;
    }

    $name = $source_names[$tid] ?? '';
    $name = mb_substr(preg_replace('/\s+/u', ' ', $name) ?? '', 0, 26);

    printf(
      "%-6d %8d %-28s %8.2f %6.1f %8d %10s %8s  %s\n",
      $round,
      $tid,
      $name !== '' ? $name : '-',
      $ms,
      $mem_delta / 1024,
      $sample,
      $mode,
      $share,
      $had_cache ? 'warm' : 'cold',
    );
  }

  _rw_bench_print_summary($round, $times_ms, $mem_deltas, $dominant_hits, $peak_bytes);
}

echo "Done.\n";
