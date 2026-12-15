<?php

declare(strict_types=1);

namespace Drupal\reliefweb_ocha_ai_helper\Dto;

use Drupal\reliefweb_ocha_ai_helper\Enum\ContentFormatLabel;
use Drupal\reliefweb_ocha_ai_helper\Exception\OchaAiHelperRequestException;

/**
 * Response body from POST /content/format/classify.
 */
final readonly class ContentFormatClassifyResponse {

  /**
   * Constructs a ContentFormatClassifyResponse.
   *
   * @param string $label
   *   Raw label string from the helper.
   * @param array<string, float> $probabilities
   *   Per-format probabilities keyed by API label strings.
   * @param array{name?: string, version?: string}|null $model
   *   Optional model metadata.
   * @param float|null $took
   *   Optional duration seconds.
   */
  public function __construct(
    public string $label,
    public array $probabilities,
    public ?array $model = NULL,
    public ?float $took = NULL,
  ) {}

  /**
   * Parse a decoded JSON object from the helper.
   *
   * @param array<string, mixed> $data
   *   Decoded response body.
   *
   * @return self
   *   Typed response.
   *
   * @throws \Drupal\reliefweb_ocha_ai_helper\Exception\OchaAiHelperRequestException
   *   When the label is empty or probabilities are not a mapping.
   */
  public static function fromArray(array $data): self {
    $label = trim((string) ($data['label'] ?? ''));
    if ($label === '') {
      throw new OchaAiHelperRequestException('content/format/classify response missing label.');
    }

    $raw_probs = $data['probabilities'] ?? NULL;
    if (!is_array($raw_probs)) {
      throw new OchaAiHelperRequestException('content/format/classify response missing probabilities.');
    }

    $probabilities = [];
    foreach ($raw_probs as $key => $value) {
      if (!is_string($key) || $key === '') {
        continue;
      }
      if (!is_int($value) && !is_float($value)) {
        continue;
      }
      $probabilities[$key] = (float) $value;
    }

    $model = NULL;
    if (isset($data['model']) && is_array($data['model'])) {
      $model = $data['model'];
    }

    $took = isset($data['took']) && (is_int($data['took']) || is_float($data['took']))
      ? (float) $data['took']
      : NULL;

    return new self(
      label: $label,
      probabilities: $probabilities,
      model: $model,
      took: $took,
    );
  }

  /**
   * Known content-format enum for the response label, if recognized.
   *
   * @return \Drupal\reliefweb_ocha_ai_helper\Enum\ContentFormatLabel|null
   *   Enum case, or NULL when the helper returned an unknown label.
   */
  public function labelEnum(): ?ContentFormatLabel {
    return ContentFormatLabel::tryFrom($this->label);
  }

  /**
   * Probability for a known format label.
   *
   * @param \Drupal\reliefweb_ocha_ai_helper\Enum\ContentFormatLabel $label
   *   Format label.
   *
   * @return float
   *   Probability, or 0.0 when absent.
   */
  public function probability(ContentFormatLabel $label): float {
    return $this->probabilities[$label->value] ?? 0.0;
  }

}
