<?php

declare(strict_types=1);

namespace Drupal\reliefweb_ocha_ai_helper\Dto;

/**
 * Request body for POST /content/format/classify.
 */
final readonly class ContentFormatClassifyRequest {

  /**
   * Constructs a ContentFormatClassifyRequest.
   *
   * @param string $title
   *   Report title as received.
   * @param string $imageBase64
   *   Preview image as raw base64 or data-URL.
   * @param int|null $pagecount
   *   Attachment page count, or NULL when unknown.
   * @param string|null $language
   *   Optional language code (accepted by helper, unused by model).
   */
  public function __construct(
    public string $title,
    public string $imageBase64,
    public ?int $pagecount = NULL,
    public ?string $language = NULL,
  ) {}

  /**
   * JSON-serializable payload for the helper.
   *
   * @return array<string, mixed>
   *   Wire-format body.
   */
  public function toArray(): array {
    $payload = [
      'title' => $this->title,
      'image_base64' => $this->imageBase64,
    ];
    if ($this->pagecount !== NULL) {
      $payload['pagecount'] = $this->pagecount;
    }
    if ($this->language !== NULL && $this->language !== '') {
      $payload['language'] = $this->language;
    }
    return $payload;
  }

}
