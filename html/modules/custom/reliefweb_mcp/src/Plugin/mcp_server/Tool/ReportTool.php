<?php

declare(strict_types=1);

namespace Drupal\reliefweb_mcp\Plugin\mcp_server\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_server\Attribute\Tool;
use Drupal\reliefweb_rivers\RiverServiceBase;
use Drupal\reliefweb_utility\Helpers\HtmlSanitizer;
use Drupal\reliefweb_utility\Helpers\HtmlSummarizer;
use Drupal\reliefweb_utility\Helpers\UrlHelper;
use Mcp\Server\ClientGateway;

/**
 * Get a list of ReliefWeb reports.
 */
#[Tool(
  id: 'reliefweb_reports',
  label: new TranslatableMarkup('ReliefWeb Reports'),
  description: new TranslatableMarkup('Provides information about ReliefWeb reports.
    Use the publication_date to filter reports by date range.
    Results are sorted by relevance and date.'),
  inputSchema: [
    'type' => 'object',
    'properties' => [
      'search' => [
        'type' => 'string',
        'description' => 'The search term for the report.',
      ],
      'primary_country' => [
        'type' => 'string',
        'description' => 'The ISO3 code of the primary country.',
      ],
      'country' => [
        'type' => 'string',
        'description' => 'The ISO3 code of the country associated with the report.',
      ],
      'organization' => [
        'type' => 'string',
        'description' => 'The full organization name or organization id associated with the report. Use the reliefweb_organizations tool to find the id.',
      ],
      'organization_type' => [
        'type' => 'string',
        'description' => 'The type of the organization associated with the report (skill://reliefweb_organization-type).',
      ],
      'disaster' => [
        'type' => 'string',
        'description' => 'The disaster associated with the report.',
      ],
      'disaster_type' => [
        'type' => 'string',
        'description' => 'The type of the disaster associated with the report (skill://reliefweb_disaster-type).',
      ],
      'theme' => [
        'type' => 'string',
        'description' => 'The theme associated with the report (skill://reliefweb_theme).',
      ],
      'content_format' => [
        'type' => 'string',
        'description' => 'The content format of the report (skill://reliefweb_content-format).',
      ],
      'language' => [
        'type' => 'string',
        'description' => 'The language of the report: en, fr, es, ar, zh.',
      ],
      'publication_date' => [
        'type' => 'string',
        'description' => 'The publication date of the report, provide start and end dates in the format YYYY-MM-DD. Example 2023-01-01 to 2023-12-31.',
      ],
      'offset' => [
        'type' => 'integer',
        'minimum' => 0,
        'description' => 'The number of items to skip before starting to collect the result set.',
      ],
      'limit' => [
        'type' => 'integer',
        'minimum' => 0,
        'maximum' => 1000,
        'description' => 'The maximum number of items to return.',
      ],
    ],
    'required' => [],
  ],
  outputSchema: [
    'type' => 'object',
    'properties' => [
      'success' => [
        'type' => 'boolean',
        'description' => 'Indicates whether the operation was successful.',
      ],
      'message' => [
        'type' => 'string',
        'description' => 'A short description of the result.',
      ],
      'data' => [
        'type' => 'array',
        'description' => 'A list of reports.',
        'items' => [
          'type' => 'object',
          'properties' => [
            'id' => [
              'type' => 'string',
              'description' => 'The report ID.',
            ],
            'title' => [
              'type' => 'string',
              'description' => 'The report title.',
            ],
            'summary' => [
              'type' => 'string',
              'description' => 'A summary of the report.',
            ],
            'url' => [
              'type' => 'string',
              'description' => 'The report URL.',
            ],
          ],
        ],
      ],
    ],
    'required' => ['success', 'message', 'data'],
  ],
  readOnly: TRUE,
  destructive: FALSE,
  idempotent: TRUE,
  openWorld: FALSE,
)]
final class ReportTool extends BaseTool {

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments, ClientGateway $gateway): array {
    $offset = max(0, $arguments['offset'] ?? 0);
    $limit = max(0, min(1000, $arguments['limit'] ?? 10));

    $name = $arguments['name'] ?? '';
    $primary_country = $arguments['primary_country'] ?? '';
    $country = $arguments['country'] ?? '';
    $organization = $arguments['organization'] ?? '';
    $organization_type = $arguments['organization_type'] ?? '';
    $disaster = $arguments['disaster'] ?? '';
    $disaster_type = $arguments['disaster_type'] ?? '';
    $theme = $arguments['theme'] ?? '';
    $content_format = $arguments['content_format'] ?? '';
    $language = $arguments['language'] ?? '';
    $publication_date = $arguments['publication_date'] ?? '';
    $search = $arguments['search'] ?? '';

    // Sanitize input values.
    $name = trim($name);
    $primary_country = $this->sanitizeInput($primary_country);
    $country = $this->sanitizeInput($country);
    $organization = $this->sanitizeInput($organization);
    $organization_type = $this->sanitizeInput($organization_type);
    $disaster = $this->sanitizeInput($disaster);
    $disaster_type = $this->sanitizeInput($disaster_type);
    $theme = $this->sanitizeInput($theme);
    $content_format = $this->sanitizeInput($content_format);
    $language = $this->sanitizeInput($language);
    $publication_date = $this->sanitizeInput($publication_date);
    $search = trim($search);

    $payload = $this->buildApiPayload((int) $limit, (int) $offset);
    $payload['query']['value'] = $search;
    $payload['sort'] = ['score:desc', 'date.original:desc'];
    if (!isset($payload['filter']['conditions'])) {
      $payload['filter']['conditions'] = [];
      $payload['filter']['operator'] = 'AND';
    }

    // Get appname from request headers.
    $app_name = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    $payload['appname'] = $app_name;

    // Build all filters.
    if ($primary_country !== '') {
      $country_term = $this->getTerm($primary_country, 'country', 'field_iso3');
      if (!$country_term) {
        return [
          'success' => FALSE,
          'message' => 'Invalid primary country.',
          'data' => [],
        ];
      }

      $payload['filter']['conditions'][] = [
        'field' => 'primary_country.id',
        'value' => $country_term->id(),
      ];
    }

    if ($country !== '') {
      $country_term = $this->getTerm($country, 'country', 'field_iso3');
      if (!$country_term) {
        return [
          'success' => FALSE,
          'message' => 'Invalid country.',
          'data' => [],
        ];
      }

      $payload['filter']['conditions'][] = [
        'field' => 'country.id',
        'value' => $country_term->id(),
      ];
    }

    if ($organization !== '') {
      $organization_term = $this->getTerm($organization, 'source', 'name');
      if (!$organization_term) {
        return [
          'success' => FALSE,
          'message' => 'Invalid organization.',
          'data' => [],
        ];
      }

      $payload['filter']['conditions'][] = [
        'field' => 'source.id',
        'value' => $organization_term->id(),
      ];
    }

    if ($organization_type !== '') {
      $organization_type_term = $this->getTerm($organization_type, 'organization_type');
      if (!$organization_type_term) {
        return [
          'success' => FALSE,
          'message' => 'Invalid organization type.',
          'data' => [],
        ];
      }

      $payload['filter']['conditions'][] = [
        'field' => 'organization_type.id',
        'value' => $organization_type_term->id(),
      ];
    }

    if ($disaster !== '') {
      $disaster_term = $this->getTerm($disaster, 'disaster');
      if (!$disaster_term) {
        return [
          'success' => FALSE,
          'message' => 'Invalid disaster.',
          'data' => [],
        ];
      }

      $payload['filter']['conditions'][] = [
        'field' => 'disaster.id',
        'value' => $disaster_term->id(),
      ];
    }

    if ($disaster_type !== '') {
      $disaster_type_term = $this->getTerm($disaster_type, 'disaster_type');
      if (!$disaster_type_term) {
        return [
          'success' => FALSE,
          'message' => 'Invalid disaster type.',
          'data' => [],
        ];
      }

      $payload['filter']['conditions'][] = [
        'field' => 'disaster_type.id',
        'value' => $disaster_type_term->id(),
      ];
    }

    if ($theme !== '') {
      $theme_term = $this->getTerm($theme, 'theme');
      if (!$theme_term) {
        return [
          'success' => FALSE,
          'message' => 'Invalid theme.',
          'data' => [],
        ];
      }

      $payload['filter']['conditions'][] = [
        'field' => 'theme.id',
        'value' => $theme_term->id(),
      ];
    }

    if ($content_format !== '') {
      $content_format_term = $this->getTerm($content_format, 'content_format');
      if (!$content_format_term) {
        return [
          'success' => FALSE,
          'message' => 'Invalid content format.',
          'data' => [],
        ];
      }

      $payload['filter']['conditions'][] = [
        'field' => 'format.id',
        'value' => $content_format_term->id(),
      ];
    }

    if ($language !== '') {
      $language_term = $this->getTerm($language, 'language', 'field_language_code');
      if (!$language_term) {
        return [
          'success' => FALSE,
          'message' => 'Invalid language.',
          'data' => [],
        ];
      }

      $payload['filter']['conditions'][] = [
        'field' => 'language.id',
        'value' => $language_term->id(),
      ];
    }

    if ($publication_date !== '') {
      $publication_date = strtolower($publication_date);
      $valid_format = preg_match('/\A([0-9]{4}-[0-9]{2}-[0-9]{2}) to ([0-9]{4}-[0-9]{2}-[0-9]{2})\z/', $publication_date, $dates) === 1;
      $from = $valid_format ? \DateTime::createFromFormat('!Y-m-d', $dates[1]) : FALSE;
      $to = $valid_format ? \DateTime::createFromFormat('!Y-m-d', $dates[2]) : FALSE;
      if ($from === FALSE || $to === FALSE || $from->format('Y-m-d') !== $dates[1] || $to->format('Y-m-d') !== $dates[2] || $from > $to) {
        return [
          'success' => FALSE,
          'message' => 'Invalid publication date range. Use YYYY-MM-DD to YYYY-MM-DD with valid, ordered dates.',
          'data' => [],
        ];
      }

      $payload['filter']['conditions'][] = [
        'field' => 'date.original',
        'value' => [
          'from' => $from->format('c'),
          'to' => $to->setTime(23, 59, 59)->format('c'),
        ],
      ];
    }

    // Fetch and process reports from the API.
    $data = $this->apiClient->request('reports', $payload, request_id: 'mcp.report');
    if ($data === NULL) {
      return [
        'success' => FALSE,
        'message' => 'Unable to retrieve reports from the ReliefWeb API. Please try again later.',
        'data' => [],
      ];
    }

    $reports = $this->parseApiData($data);
    $output = [];

    if (!empty($reports)) {
      foreach ($reports as $report) {
        $output[] = [
          'id' => (string) $report['id'],
          'title' => $report['title'] ?? '',
          'summary' => $report['summary'] ?? '',
          'url' => $report['url'] ?? '',
          'origin' => $report['origin'] ?? '',
          'files' => $report['files'] ?? [],
        ];
      }
    }

    return [
      'success' => TRUE,
      'message' => match(count($output)) {
        0 => 'No reports found.',
        1 => 'One report found.',
        default => count($output) . ' reports found.',
      },
      'data' => $output,
    ];
  }

  /**
   * Build the API payload for related content / fallback requests.
   *
   * @param int $limit
   *   Result limit.
   * @param int $offset
   *   Result offset.
   *
   * @return array
   *   API payload.
   */
  protected function buildApiPayload(int $limit, int $offset = 0): array {
    $payload = $this->getReportRiverApiPayload();
    $payload['limit'] = $limit;
    $payload['offset'] = $offset;
    $payload['fields']['include'][] = 'disaster.id';
    $payload['fields']['include'][] = 'theme.id';
    $payload['fields']['include'][] = 'format.id';
    $payload['fields']['include'][] = 'disaster_type.id';
    $payload['fields']['include'][] = 'language.id';
    $payload['fields']['include'][] = 'origin';

    return $payload;
  }

  /**
   * Get the base report river API payload.
   *
   * @return array
   *   Base API payload from the report river service.
   */
  protected function getReportRiverApiPayload(): array {
    return RiverServiceBase::getRiverApiPayload('report', 'report');
  }

  /**
   * Parse API data into a structured array of reports.
   *
   * @param array $api_data
   *   The raw API data.
   *
   * @return array
   *   The parsed reports.
   */
  public function parseApiData(array $api_data) {
    // Retrieve the API data (with backward compatibility).
    $items = $api_data['items'] ?? $api_data['data'] ?? [];

    // Parse the entities retrieved from the API.
    $entities = [];
    foreach ($items as $item) {
      $fields = $item['fields'];
      $title = $fields['title'];

      // Summary.
      $summary = '';
      // Always show the headline summary if available.
      if (!empty($fields['headline']['summary'])) {
        // The headline summary is plain text.
        $summary = $fields['headline']['summary'];
      }
      elseif (!empty($fields['summary'])) {
        $summary = $fields['summary'];
      }
      elseif (!empty($fields['body-html'])) {
        // Summarize the body. The average headline summary length is 182
        // characters so 200 characters sounds reasonable as there is often
        // date or location information at the beginning of the normal body
        // text, so we add a bit of margin to have more useful information in
        // the generated summary.
        // @todo do the summarization in the template instead?
        $body = HtmlSanitizer::sanitize($fields['body-html']);
        $summary = HtmlSummarizer::summarize($body, 200);
      }

      // Tags (countries, sources etc.).
      $tags = [];

      // Countries.
      $countries = [];
      foreach ($fields['country'] ?? [] as $country) {
        $countries[] = [
          'name' => $country['name'],
          'shortname' => $country['shortname'] ?? $country['name'],
          'code' => $country['iso3'] ?? '',
          'main' => !empty($country['primary']),
        ];
      }
      $tags['country'] = $countries;

      // Sources.
      $sources = [];
      foreach ($fields['source'] ?? [] as $source) {
        $sources[] = [
          'name' => $source['name'],
          'shortname' => $source['shortname'] ?? $source['name'],
        ];
      }
      $tags['source'] = $sources;

      // Languages.
      $languages = [];
      foreach ($fields['language'] ?? [] as $language) {
        $languages[] = [
          'name' => $language['name'],
          'code' => $language['code'],
        ];
      }
      $tags['language'] = $languages;

      // Determine document type.
      $format = '';
      if (!empty($fields['format'])) {
        if (isset($fields['format']['name'])) {
          $format = $fields['format']['name'];
        }
        elseif (isset($fields['format'][0]['name'])) {
          $format = $fields['format'][0]['name'];
        }
      }

      // Base article data.
      $data = [
        'id' => $item['id'],
        'bundle' => 'report',
        'title' => $title,
        'summary' => $summary,
        'format' => $format,
        'tags' => $tags,
        'origin' => $fields['origin'] ?? '',
      ];

      // Url to the article.
      if (isset($fields['url_alias'])) {
        $data['url'] = UrlHelper::stripDangerousProtocols($fields['url_alias']);
      }
      else {
        $data['url'] = UrlHelper::getAliasFromPath('/node/' . $item['id']);
      }

      // Creation and publication dates.
      if (isset($fields['date']['created'])) {
        $data['posted'] = $this->createDate($fields['date']['created']);
      }
      if (isset($fields['date']['original'])) {
        $data['published'] = $this->createDate($fields['date']['original']);
      }

      // Attachments.
      $data['files'] = [];
      if (!empty($fields['file'])) {
        foreach ($fields['file'] as $file) {
          $data['files'][] = [
            'name' => $file['filename'] ?? '',
            'url' => UrlHelper::stripDangerousProtocols($file['url'] ?? ''),
          ];
        }
      }

      $entities[$item['id']] = $data;
    }

    return $entities;
  }

  /**
   * Creates a DateTime object from a given date string in UTC timezone.
   *
   * @param string $date
   *   The date string.
   *
   * @return \DateTime
   *   The DateTime object.
   */
  public function createDate(string $date) {
    return new \DateTime($date, new \DateTimeZone('UTC'));
  }

}
