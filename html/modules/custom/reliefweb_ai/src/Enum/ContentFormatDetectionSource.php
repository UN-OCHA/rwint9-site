<?php

declare(strict_types=1);

namespace Drupal\reliefweb_ai\Enum;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * How report content format was resolved by post-classification heuristics.
 */
enum ContentFormatDetectionSource: string {

  case UnSymbol = 'un_symbol';
  case TitleKeyword = 'title_keyword';
  case NoFileDefault = 'no_file_default';
  case TitleImage = 'title_image';
  case SourceHistory = 'source_history';
  case OtherDefault = 'other_default';
  case None = 'none';

  /**
   * Build a short note for the simulation comparison UI.
   *
   * The simulated content-format term is shown separately; this note only
   * attributes the cascade step (optionally with a short detail).
   *
   * @param string|null $matched_symbol
   *   Matched UN document symbol when source is UnSymbol.
   * @param string|null $detail
   *   Extra detail (keyword, label, history share, or miss reason).
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   Inline note shown next to the simulated content format value.
   */
  public function simulationNote(?string $matched_symbol = NULL, ?string $detail = NULL): TranslatableMarkup {
    $label = $this->sourceLabel();
    $extra = match ($this) {
      self::UnSymbol => ($matched_symbol !== NULL && $matched_symbol !== '')
        ? $matched_symbol
        : NULL,
      // Keyword / history / classifier-miss detail; skip TitleImage label
      // (the simulated term already shows the format).
      self::TitleKeyword, self::SourceHistory, self::None => ($detail !== NULL && $detail !== '')
        ? $detail
        : NULL,
      default => NULL,
    };

    if ($extra !== NULL) {
      return new TranslatableMarkup('(source: @label — @detail)', [
        '@label' => $label,
        '@detail' => $extra,
      ]);
    }

    return new TranslatableMarkup('(source: @label)', ['@label' => $label]);
  }

  /**
   * Build a short editorial revision-log clause for this resolution.
   *
   * @param string|null $matched_symbol
   *   Matched UN document symbol when source is UnSymbol.
   * @param string|null $detail
   *   Extra detail (keyword, label, history share) when applicable.
   *
   * @return string
   *   Plain English revision-log clause ending with a period.
   */
  public function revisionLogMessage(?string $matched_symbol = NULL, ?string $detail = NULL): string {
    $attribution = $this->revisionLogAttribution($matched_symbol, $detail);

    return match ($this) {
      self::UnSymbol => 'Content format set to UN Document (' . $attribution . ').',
      self::TitleKeyword => 'Content format set via title keyword (' . $attribution . ').',
      self::NoFileDefault => 'Content format set to News and Press Release (' . $attribution . ').',
      self::TitleImage => $detail !== NULL && $detail !== ''
        ? 'Content format set to ' . $detail . ' (' . $attribution . ').'
        : 'Content format set via title-image classify (' . $attribution . ').',
      self::SourceHistory => 'Content format set via source history (' . $attribution . ').',
      self::OtherDefault => 'Content format set to Other (' . $attribution . ').',
      self::None => 'Content format left to classifier (' . $attribution . ').',
    };
  }

  /**
   * Human-readable cascade source label for UI and logs.
   *
   * @return string
   *   Short source label (not translated; used inside @placeholders).
   */
  public function sourceLabel(): string {
    return match ($this) {
      self::UnSymbol => 'UN Symbol',
      self::TitleKeyword => 'Title Keyword',
      self::NoFileDefault => 'No File Default',
      self::TitleImage => 'Title + Preview',
      self::SourceHistory => 'Source History',
      self::OtherDefault => 'Other Default',
      self::None => 'Classifier',
    };
  }

  /**
   * Build the "source: …" attribution clause for revision logs.
   *
   * @param string|null $matched_symbol
   *   Matched UN document symbol when source is UnSymbol.
   * @param string|null $detail
   *   Extra detail when applicable.
   *
   * @return string
   *   Attribution without surrounding parentheses.
   */
  private function revisionLogAttribution(?string $matched_symbol, ?string $detail): string {
    $label = $this->sourceLabel();
    $extra = match ($this) {
      self::UnSymbol => ($matched_symbol !== NULL && $matched_symbol !== '')
        ? $matched_symbol
        : NULL,
      self::TitleKeyword => ($detail !== NULL && $detail !== '')
        ? '"' . $detail . '"'
        : NULL,
      self::SourceHistory, self::None => ($detail !== NULL && $detail !== '')
        ? $detail
        : NULL,
      // Title + Preview already names the format in the main clause; omit
      // repeating the classifier label in the attribution.
      default => NULL,
    };

    if ($extra !== NULL) {
      return 'source: ' . $label . ' — ' . $extra;
    }

    return 'source: ' . $label;
  }

}
