<?php

declare(strict_types=1);

namespace Drupal\reliefweb_ai\Enum;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * How report content format was resolved by post-classification heuristics.
 */
enum ContentFormatDetectionSource: string {

  case UnSymbol = 'un_symbol';

  /**
   * Build a short note for the simulation comparison UI.
   *
   * @param string|null $matched_symbol
   *   Matched UN symbol when applicable.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   Inline note shown next to the simulated content format value.
   */
  public function simulationNote(?string $matched_symbol = NULL): TranslatableMarkup {
    return match ($this) {
      self::UnSymbol => $matched_symbol !== NULL && $matched_symbol !== ''
        ? new TranslatableMarkup('(UN symbol: @symbol)', ['@symbol' => $matched_symbol])
        : new TranslatableMarkup('(UN symbol)'),
    };
  }

  /**
   * Build a short editorial revision-log clause for this resolution.
   *
   * @param string|null $matched_symbol
   *   Matched UN symbol when applicable.
   *
   * @return string
   *   Plain English revision-log clause ending with a period.
   */
  public function revisionLogMessage(?string $matched_symbol = NULL): string {
    return match ($this) {
      self::UnSymbol => $matched_symbol !== NULL && $matched_symbol !== ''
        ? 'Content format set to UN Document (symbol ' . $matched_symbol . ').'
        : 'Content format set to UN Document (UN symbol detected).',
    };
  }

}
