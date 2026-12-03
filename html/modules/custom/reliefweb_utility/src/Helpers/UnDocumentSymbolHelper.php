<?php

declare(strict_types=1);

namespace Drupal\reliefweb_utility\Helpers;

/**
 * Detects UN document symbols in plain text or MuPDF stext page spans.
 *
 * Matches classic ODS (Official Document System) symbols (A/*, S/*, A/HRC/*)
 * and committee-style codes (e.g. COAG:LI/4/2026/4), typically from a PDF
 * page-1 header band.
 */
final class UnDocumentSymbolHelper {

  /**
   * Default number of top visual lines treated as the header.
   */
  public const DEFAULT_HEADER_LINES = 8;

  /**
   * Normalize dashes and whitespace for symbol matching.
   *
   * @param string $text
   *   Raw text.
   *
   * @return string
   *   Normalized text.
   */
  public static function normalize(string $text): string {
    $text = str_replace(["\u{2013}", "\u{2014}", '–', '—'], '-', $text);
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    return trim($text);
  }

  /**
   * Find ODS-style and committee-style UN symbols in text.
   *
   * @param string $text
   *   Text to scan (title, header band, etc.).
   *
   * @return list<string>
   *   Distinct matched symbols in discovery order.
   */
  public static function findInText(string $text): array {
    $text = static::normalize($text);
    if ($text === '') {
      return [];
    }

    $found = [];

    // Allowlisted organ/series prefixes + slash-separated segments.
    // Longer prefixes first so A/HRC wins over A, TD/B over shorter forms, etc.
    // S/PV.* (e.g. S/PV.6949) is matched via short prefix S + post-filter
    // exception below; it is not a multi-slash ODS path.
    // @todo use an array of prefixes for easier maintenance?
    $prefix = '(?:A\/HRC|A\/RES|S\/RES|S\/PRST|A\/AC\.?\d*|E\/CN\.?\d*|E\/ECE|ST\/SGB|ST\/AI|CRC\/C|CEDAW\/C|CCPR\/C|CAT\/C|CMW\/C|CRPD\/C|CERD\/C|CED\/C|TD\/B|HR\/PUB|JIU\/REP|ICC-ASP|DP\/FPA|DP\/OPS|DP\/CRR|AFR\/RC\d*|WPR\/RC\d*|PBC|FCCC|UNW|UNICEF|DP|A|S|E|ST)';
    // Parentheses allowed as balanced (...) inside a segment (e.g. EX(68)),
    // not as a trailing outer parenthesis from titles like (S/2018/1031).
    $segment = '[A-Z0-9][A-Z0-9.\-]*(?:\([A-Z0-9.\-]+\))?[A-Z0-9.\-]*';
    $ods_symbol = $prefix . '(?:\/' . $segment . ')+';
    $ods_pattern = '/(?<![A-Z0-9\/])(' . $ods_symbol . ')(?:\s*-\s*(' . $ods_symbol . '))?(?![A-Z0-9\/])/i';
    if (preg_match_all($ods_pattern, $text, $matches, PREG_SET_ORDER)) {
      foreach ($matches as $match) {
        $parts = array_values(array_filter([
          $match[1] ?? '',
          $match[2] ?? '',
        ], static fn(string $v): bool => $v !== ''));
        if ($parts === []) {
          continue;
        }
        // Require at least 2 slashes for ODS paths; S/PV.* meeting records are
        // the known 1-slash exception (e.g. S/PV.6949).
        $parts = array_values(array_filter(
          $parts,
          static function (string $symbol): bool {
            if (substr_count($symbol, '/') >= 2) {
              return TRUE;
            }
            return (bool) preg_match('/^S\/PV\./i', $symbol);
          },
        ));
        if ($parts === []) {
          continue;
        }
        $key = implode('-', $parts);
        $found[$key] = $key;
      }
    }

    // Committee / working-group style symbols, e.g. COAG:LI/4/2026/4.
    // Require ACRONYM:segment plus at least one slash path (keeps precision).
    $committee_pattern = '/\b([A-Z]{2,12}:[A-Z0-9]{1,16}(?:\/[A-Z0-9]{1,16})+)\b/';
    if (preg_match_all($committee_pattern, $text, $committee_matches)) {
      foreach ($committee_matches[1] as $symbol) {
        $found[$symbol] = $symbol;
      }
    }

    return array_values($found);
  }

  /**
   * Cluster page spans into visual text lines (top → bottom, LTR within line).
   *
   * @param list<array{text?: string, x?: float, y?: float, w?: float, h?: float, size?: float}> $spans
   *   MuPDF stext spans for one page.
   *
   * @return list<string>
   *   Normalized line texts ordered from top of page.
   */
  public static function clusterLines(array $spans): array {
    $usable = [];
    foreach ($spans as $span) {
      if (!is_array($span)) {
        continue;
      }
      $text = static::normalize((string) ($span['text'] ?? ''));
      if ($text === '') {
        continue;
      }
      $usable[] = [
        'text' => $text,
        'x' => (float) ($span['x'] ?? 0.0),
        'y' => (float) ($span['y'] ?? 0.0),
        'h' => max(1.0, (float) ($span['h'] ?? 0.0)),
      ];
    }
    if ($usable === []) {
      return [];
    }

    usort($usable, static function (array $a, array $b): int {
      $dy = $a['y'] <=> $b['y'];
      return $dy !== 0 ? $dy : ($a['x'] <=> $b['x']);
    });

    // Spans whose tops are within ~0.6 of line height belong to the same row.
    $rows = [];
    foreach ($usable as $span) {
      $placed = FALSE;
      foreach ($rows as &$row) {
        $tolerance = max(3.0, 0.6 * max($row['h'], $span['h']));
        if (abs($span['y'] - $row['y']) <= $tolerance) {
          $row['spans'][] = $span;
          $row['y'] = min($row['y'], $span['y']);
          $row['h'] = max($row['h'], $span['h']);
          $placed = TRUE;
          break;
        }
      }
      unset($row);
      if (!$placed) {
        $rows[] = [
          'y' => $span['y'],
          'h' => $span['h'],
          'spans' => [$span],
        ];
      }
    }

    usort($rows, static fn(array $a, array $b): int => $a['y'] <=> $b['y']);

    $lines = [];
    foreach ($rows as $row) {
      $spans_in_row = $row['spans'];
      usort($spans_in_row, static fn(array $a, array $b): int => $a['x'] <=> $b['x']);
      $line = static::normalize(implode(' ', array_map(
        static fn(array $span): string => $span['text'],
        $spans_in_row,
      )));
      if ($line !== '') {
        $lines[] = $line;
      }
    }
    return $lines;
  }

  /**
   * Find UN symbols among the top-N visual lines of a page's spans.
   *
   * @param list<array{text?: string, x?: float, y?: float, w?: float, h?: float, size?: float}> $spans
   *   MuPDF stext spans for one page (typically page 1).
   * @param int $header_lines
   *   Number of top lines to treat as the header band.
   *
   * @return list<string>
   *   Distinct matched symbols from the header band.
   */
  public static function findInPageSpans(
    array $spans,
    int $header_lines = self::DEFAULT_HEADER_LINES,
  ): array {
    $all_lines = static::clusterLines($spans);
    $header = array_slice($all_lines, 0, max(1, $header_lines));

    $header_text = static::normalize(implode(' ', $header));
    $symbols = static::findInText($header_text);
    if ($symbols !== []) {
      return $symbols;
    }

    $by_line = [];
    foreach ($header as $line) {
      foreach (static::findInText($line) as $symbol) {
        $by_line[$symbol] = $symbol;
      }
    }
    return array_values($by_line);
  }

  /**
   * Detect symbols in header and elsewhere on the page (for diagnostics).
   *
   * @param list<array{text?: string, x?: float, y?: float, w?: float, h?: float, size?: float}> $spans
   *   MuPDF stext spans for one page.
   * @param int $header_lines
   *   Number of top lines to treat as the header band.
   *
   * @return array{
   *   symbols: list<string>,
   *   header_lines: list<string>,
   *   header_text: string,
   *   page_symbols: list<string>,
   *   header_line_count: int
   *   }
   *   Header hits plus full-page symbols for comparison.
   */
  public static function detectInPageSpans(
    array $spans,
    int $header_lines = self::DEFAULT_HEADER_LINES,
  ): array {
    $all_lines = static::clusterLines($spans);
    $header = array_slice($all_lines, 0, max(1, $header_lines));
    $header_text = static::normalize(implode(' ', $header));
    $symbols = static::findInPageSpans($spans, $header_lines);
    $page_symbols = static::findInText(static::normalize(implode(' ', $all_lines)));

    return [
      'symbols' => $symbols,
      'header_lines' => $header,
      'header_text' => $header_text,
      'page_symbols' => $page_symbols,
      'header_line_count' => count($header),
    ];
  }

}
