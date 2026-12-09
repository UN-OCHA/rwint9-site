<?php

declare(strict_types=1);

namespace Drupal\reliefweb_ocha_ai_helper\Exception;

/**
 * Thrown when an ocha_ai_helper HTTP request cannot be completed successfully.
 */
final class OchaAiHelperRequestException extends \RuntimeException {

  /**
   * Constructs an OchaAiHelperRequestException.
   *
   * @param string $message
   *   Error message.
   * @param int|null $statusCode
   *   HTTP status when known.
   * @param string|null $responseBody
   *   Raw response body when known.
   * @param \Throwable|null $previous
   *   Previous exception.
   */
  public function __construct(
    string $message,
    public readonly ?int $statusCode = NULL,
    public readonly ?string $responseBody = NULL,
    ?\Throwable $previous = NULL,
  ) {
    parent::__construct($message, $statusCode ?? 0, $previous);
  }

}
