<?php

declare(strict_types=1);

namespace Drupal\reliefweb_ocha_ai_helper\Dto;

use Drupal\reliefweb_ocha_ai_helper\Exception\OchaAiHelperRequestException;

/**
 * Response body from POST /text/deduplicate/embed.
 */
final readonly class TextDeduplicateEmbedResponse {

  /**
   * Constructs a TextDeduplicateEmbedResponse.
   *
   * @param list<list<float>> $embeddings
   *   Embedding vectors, index-aligned with request texts.
   * @param float|null $took
   *   Optional duration seconds.
   */
  public function __construct(
    public array $embeddings,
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
   *   When embeddings are missing or contain non-numeric values.
   */
  public static function fromArray(array $data): self {
    $raw = $data['embeddings'] ?? NULL;
    if (!is_array($raw)) {
      throw new OchaAiHelperRequestException('text/deduplicate/embed response missing embeddings.');
    }

    $embeddings = [];
    foreach ($raw as $item) {
      if (!is_array($item) || $item === []) {
        throw new OchaAiHelperRequestException('text/deduplicate/embed response contains a non-array embedding.');
      }
      $vector = [];
      foreach ($item as $value) {
        if (!is_int($value) && !is_float($value)) {
          throw new OchaAiHelperRequestException('text/deduplicate/embed response contains a non-numeric embedding value.');
        }
        $vector[] = (float) $value;
      }
      $embeddings[] = $vector;
    }

    $took = isset($data['took']) && (is_int($data['took']) || is_float($data['took']))
      ? (float) $data['took']
      : NULL;

    return new self(
      embeddings: $embeddings,
      took: $took,
    );
  }

}
