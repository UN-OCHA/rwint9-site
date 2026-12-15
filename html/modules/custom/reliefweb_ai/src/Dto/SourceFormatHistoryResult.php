<?php

declare(strict_types=1);

namespace Drupal\reliefweb_ai\Dto;

use Drupal\reliefweb_ai\Enum\ContentFormatTermKey;

/**
 * Dominant format result from a source's recent content-format distribution.
 */
final readonly class SourceFormatHistoryResult {

  /**
   * Constructs a SourceFormatHistoryResult.
   *
   * @param \Drupal\reliefweb_ai\Enum\ContentFormatTermKey $termKey
   *   Dominant content-format key.
   * @param float $share
   *   Share of samples with that format (0–1).
   * @param int $sampleSize
   *   Number of reports in the sample.
   */
  public function __construct(
    public ContentFormatTermKey $termKey,
    public float $share,
    public int $sampleSize,
  ) {}

}
