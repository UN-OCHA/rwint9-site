<?php

declare(strict_types=1);

namespace Drupal\reliefweb_ai\Dto;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\reliefweb_ai\Enum\ContentFormatDetectionSource;

/**
 * Outcome of resolving a report's content format via heuristics.
 */
final readonly class ReportContentFormatDetectionResult {

  /**
   * Constructs a ReportContentFormatDetectionResult.
   *
   * @param int|string|null $termId
   *   Content format taxonomy term ID to apply, or NULL when not applying.
   * @param \Drupal\reliefweb_ai\Enum\ContentFormatDetectionSource $source
   *   How the format was resolved.
   * @param string|null $matchedSymbol
   *   Matched UN document symbol when source is UnSymbol.
   * @param string|null $detail
   *   Optional detail for messaging (e.g. title-image classifier label or miss
   *   reason).
   */
  public function __construct(
    public int|string|null $termId,
    public ContentFormatDetectionSource $source,
    public ?string $matchedSymbol = NULL,
    public ?string $detail = NULL,
  ) {}

  /**
   * Whether this outcome should override the classifier content format.
   *
   * @return bool
   *   TRUE when a heuristic hit produced a term ID to apply.
   */
  public function shouldApply(): bool {
    return $this->source !== ContentFormatDetectionSource::None
      && $this->termId !== NULL
      && $this->termId !== '';
  }

  /**
   * Build a short note for the simulation comparison UI.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   Inline note shown next to the simulated content format value.
   */
  public function formatSimulationNote(): TranslatableMarkup {
    return $this->source->simulationNote($this->matchedSymbol, $this->detail);
  }

  /**
   * Build a short editorial revision-log clause for this outcome.
   *
   * @return string
   *   Plain English revision-log clause ending with a period.
   */
  public function formatRevisionLogMessage(): string {
    return $this->source->revisionLogMessage($this->matchedSymbol, $this->detail);
  }

}
