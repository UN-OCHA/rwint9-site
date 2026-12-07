<?php

declare(strict_types=1);

namespace Drupal\reliefweb_ocha_ai_helper\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\reliefweb_ocha_ai_helper\Dto\ContentFormatClassifyRequest;
use Drupal\reliefweb_ocha_ai_helper\Dto\ContentFormatClassifyResponse;
use Drupal\reliefweb_ocha_ai_helper\Dto\TextDeduplicateEmbedRequest;
use Drupal\reliefweb_ocha_ai_helper\Dto\TextDeduplicateEmbedResponse;
use Drupal\reliefweb_ocha_ai_helper\Exception\OchaAiHelperRequestException;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;

/**
 * Typed HTTP client for the ocha_ai_helper service.
 */
final class OchaAiHelperClient {

  /**
   * Constructs an OchaAiHelperClient.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   Config factory.
   * @param \GuzzleHttp\ClientInterface $httpClient
   *   HTTP client.
   */
  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ClientInterface $httpClient,
  ) {}

  /**
   * Whether a non-empty helper base URL is configured.
   *
   * @return bool
   *   TRUE when base_url is set.
   */
  public function isConfigured(): bool {
    return $this->getBaseUrl() !== '';
  }

  /**
   * Configured helper base URL without a trailing slash.
   *
   * @return string
   *   Base URL, or empty string when unset.
   */
  public function getBaseUrl(): string {
    $configured = $this->configFactory
      ->get('reliefweb_ocha_ai_helper.settings')
      ->get('base_url');
    return rtrim(trim((string) ($configured ?? '')), '/');
  }

  /**
   * Default HTTP timeout from config.
   *
   * @return float
   *   Timeout in seconds (at least 1).
   */
  public function getDefaultTimeout(): float {
    $configured = $this->configFactory
      ->get('reliefweb_ocha_ai_helper.settings')
      ->get('timeout');
    return max(1.0, (float) ($configured ?? 30));
  }

  /**
   * Build an absolute URL from a helper path.
   *
   * @param string $path
   *   Path beginning with / (leading slash added if missing).
   *
   * @return string
   *   Absolute URL.
   *
   * @throws \Drupal\reliefweb_ocha_ai_helper\Exception\OchaAiHelperRequestException
   *   When base_url is empty.
   */
  public function buildUrl(string $path): string {
    $base = $this->getBaseUrl();
    if ($base === '') {
      throw new OchaAiHelperRequestException('ocha_ai_helper base_url is empty.');
    }
    $path = '/' . ltrim(trim($path), '/');
    return $base . $path;
  }

  /**
   * POST content/format/classify.
   *
   * @param \Drupal\reliefweb_ocha_ai_helper\Dto\ContentFormatClassifyRequest $request
   *   Classify request.
   * @param float|null $timeout
   *   Timeout override, or NULL for the configured default.
   *
   * @return \Drupal\reliefweb_ocha_ai_helper\Dto\ContentFormatClassifyResponse
   *   Typed response.
   *
   * @throws \Drupal\reliefweb_ocha_ai_helper\Exception\OchaAiHelperRequestException
   *   When the request fails or the response is invalid.
   */
  public function classifyContentFormat(ContentFormatClassifyRequest $request, ?float $timeout = NULL): ContentFormatClassifyResponse {
    $data = $this->postJson('/content/format/classify', $request->toArray(), $timeout);
    return ContentFormatClassifyResponse::fromArray($data);
  }

  /**
   * POST text/deduplicate/embed.
   *
   * @param \Drupal\reliefweb_ocha_ai_helper\Dto\TextDeduplicateEmbedRequest $request
   *   Embed request.
   * @param float|null $timeout
   *   Timeout override, or NULL for the configured default.
   *
   * @return \Drupal\reliefweb_ocha_ai_helper\Dto\TextDeduplicateEmbedResponse
   *   Typed response.
   *
   * @throws \Drupal\reliefweb_ocha_ai_helper\Exception\OchaAiHelperRequestException
   *   When the request fails or the response is invalid.
   */
  public function embedTextDeduplicate(TextDeduplicateEmbedRequest $request, ?float $timeout = NULL): TextDeduplicateEmbedResponse {
    $data = $this->postJson('/text/deduplicate/embed', $request->toArray(), $timeout);
    return TextDeduplicateEmbedResponse::fromArray($data);
  }

  /**
   * POST text/deduplicate/embed to an absolute URL (CLI/debug override).
   *
   * @param string $url
   *   Absolute http(s) URL.
   * @param \Drupal\reliefweb_ocha_ai_helper\Dto\TextDeduplicateEmbedRequest $request
   *   Embed request.
   * @param float|null $timeout
   *   Timeout override, or NULL for the configured default.
   *
   * @return \Drupal\reliefweb_ocha_ai_helper\Dto\TextDeduplicateEmbedResponse
   *   Typed response.
   *
   * @throws \Drupal\reliefweb_ocha_ai_helper\Exception\OchaAiHelperRequestException
   *   When the request fails or the response is invalid.
   */
  public function embedTextDeduplicateToUrl(string $url, TextDeduplicateEmbedRequest $request, ?float $timeout = NULL): TextDeduplicateEmbedResponse {
    $data = $this->postJsonToUrl($url, $request->toArray(), $timeout);
    return TextDeduplicateEmbedResponse::fromArray($data);
  }

  /**
   * POST JSON to an absolute URL.
   *
   * @param string $url
   *   Absolute URL.
   * @param array<string, mixed> $payload
   *   JSON body.
   * @param float|null $timeout
   *   Timeout override, or NULL for the configured default.
   *
   * @return array<string, mixed>
   *   Decoded JSON object/array.
   *
   * @throws \Drupal\reliefweb_ocha_ai_helper\Exception\OchaAiHelperRequestException
   *   When the request fails or the response is invalid.
   */
  private function postJsonToUrl(string $url, array $payload, ?float $timeout = NULL): array {
    $url = trim($url);
    if ($url === '') {
      throw new OchaAiHelperRequestException('ocha_ai_helper URL is empty.');
    }

    $timeout = max(1.0, $timeout ?? $this->getDefaultTimeout());

    try {
      $response = $this->httpClient->request('POST', $url, [
        RequestOptions::TIMEOUT => $timeout,
        RequestOptions::CONNECT_TIMEOUT => $timeout,
        RequestOptions::HTTP_ERRORS => FALSE,
        RequestOptions::JSON => $payload,
      ]);
    }
    catch (GuzzleException $exception) {
      throw new OchaAiHelperRequestException(
        'ocha_ai_helper request failed: ' . $exception->getMessage(),
        previous: $exception,
      );
    }

    $status = $response->getStatusCode();
    $body = (string) $response->getBody();
    $data = json_decode($body, TRUE);
    if ($status < 200 || $status >= 300 || !is_array($data)) {
      throw new OchaAiHelperRequestException(
        sprintf(
          'ocha_ai_helper HTTP %d: %s',
          $status,
          mb_substr($body, 0, 500),
        ),
        statusCode: $status,
        responseBody: $body,
      );
    }

    return $data;
  }

  /**
   * POST JSON to a helper path.
   *
   * @param string $path
   *   Helper path.
   * @param array<string, mixed> $payload
   *   JSON body.
   * @param float|null $timeout
   *   Timeout override, or NULL for the configured default.
   *
   * @return array<string, mixed>
   *   Decoded JSON object/array.
   *
   * @throws \Drupal\reliefweb_ocha_ai_helper\Exception\OchaAiHelperRequestException
   *   When the request fails or the response is invalid.
   */
  private function postJson(string $path, array $payload, ?float $timeout = NULL): array {
    return $this->postJsonToUrl($this->buildUrl($path), $payload, $timeout);
  }

}
