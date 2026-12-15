ReliefWeb - OCHA AI Helper
==========================

Drupal HTTP client for the `ocha_ai_helper` service (embeddings and content
format classification). Used by `reliefweb_ai` and `reliefweb_content_analyzer`.

## Configuration

`reliefweb_ocha_ai_helper.settings`:

- `base_url` — helper host (scheme + host, no trailing slash required)
- `timeout` — default HTTP timeout in seconds

## Client

Inject `OchaAiHelperClient` (service `reliefweb_ocha_ai_helper.client`):

- `classifyContentFormat(ContentFormatClassifyRequest): ContentFormatClassifyResponse`
- `embedTextDeduplicate(TextDeduplicateEmbedRequest): TextDeduplicateEmbedResponse`
- `embedTextDeduplicateToUrl(string $url, TextDeduplicateEmbedRequest): TextDeduplicateEmbedResponse` — absolute URL override (e.g. Drush)

Failures throw `OchaAiHelperRequestException`.

`ContentFormatLabel` enumerates the helper’s content-format API labels.
Classify responses expose `labelEnum()` for known labels (NULL if unknown).
