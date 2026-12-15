<?php

declare(strict_types=1);

namespace Drupal\reliefweb_ocha_ai_helper\Dto;

/**
 * Request body for POST /text/deduplicate/embed.
 */
final readonly class TextDeduplicateEmbedRequest {

  /**
   * Constructs a TextDeduplicateEmbedRequest.
   *
   * @param list<string> $texts
   *   Texts to embed (order preserved).
   * @param string $language
   *   Language code (accepted by helper, unused by multilingual model).
   */
  public function __construct(
    public array $texts,
    public string $language = 'en',
  ) {}

  /**
   * JSON-serializable payload for the helper.
   *
   * @return array{language: string, texts: list<string>}
   *   Wire-format body.
   */
  public function toArray(): array {
    return [
      'language' => $this->language,
      'texts' => array_values($this->texts),
    ];
  }

}
