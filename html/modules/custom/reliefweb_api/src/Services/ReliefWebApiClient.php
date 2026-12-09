<?php

declare (strict_types=1);

namespace Drupal\reliefweb_api\Services;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Url;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Promise\Utils;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * ReliefWeb API client service class.
 */
class ReliefWebApiClient implements ReliefWebApiClientInterface {

  /**
   * The base API URL.
   *
   * @var string
   */
  protected string $apiUrl;

  /**
   * The external API URL.
   *
   * @var string
   */
  protected string $apiUrlExternal;


  /**
   * The appname parameter to pass to the API request.
   *
   * @var string
   */
  protected string $appname;

  /**
   * Whether to verify the certificate when performing a request.
   *
   * @var bool
   */
  protected bool $verifySsl;

  /**
   * Flag to indicate if the API request results should be cached.
   *
   * @var bool
   */
  protected bool $cacheEnabled;

  /**
   * The cache lifetime in seconds.
   *
   * @var int
   */
  protected int $cacheLifetime;

  /**
   * How long to remember failed queries before retrying.
   *
   * @var int
   */
  protected int $failureCacheLifetime;

  /**
   * The cache namespace for the cache Ids and tags.
   *
   * @var string
   */
  protected string $cacheNamespace;

  /**
   * Request timeout in seconds from config.
   *
   * @var int
   */
  protected int $requestTimeout;

  /**
   * Map API resources to cache tags.
   *
   * @var array
   */
  protected array $cacheTags = [
    'blog' => ['node_list:blog_post'],
    'reports' => ['node_list:report'],
    'jobs' => ['node_list:job'],
    'training' => ['node_list:training'],
    'topics' => ['node_list:topic'],
    'countries' => ['taxonomy_term_list:country'],
    'disasters' => ['taxonomy_term_list:disaster'],
    'sources' => ['taxonomy_term_list:source'],
  ];

  /**
   * Constructor.
   *
   * @param \Drupal\Core\Cache\CacheBackendInterface $cacheBackend
   *   The cache backend.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory service.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \GuzzleHttp\ClientInterface $httpClient
   *   The HTTP client service.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $loggerFactory
   *   The logger factory service.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   */
  public function __construct(
    protected CacheBackendInterface $cacheBackend,
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
    protected ClientInterface $httpClient,
    protected LoggerChannelFactoryInterface $loggerFactory,
    protected RequestStack $requestStack,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function request(
    string $resource,
    ?array $payload = NULL,
    bool $decode = TRUE,
    ?int $timeout = NULL,
    bool $cache_enabled = TRUE,
    string $method = 'POST',
    array $headers = [],
    bool $refresh = FALSE,
    ?CacheableMetadata $cacheability = NULL,
    ?string $request_id = NULL,
  ): array|string|null {
    $queries = [
      $resource => [
        'method' => $method,
        'resource' => $resource,
        'payload' => $payload,
        'headers' => $headers,
        'refresh' => $refresh,
        'request_id' => $request_id,
      ],
    ];

    $results = $this->requestMultiple($queries, $decode, $timeout, $cache_enabled, $cacheability);
    return $results[$resource] ?? NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function requestMultiple(
    array $queries,
    bool $decode = TRUE,
    ?int $timeout = NULL,
    bool $cache_enabled = TRUE,
    ?CacheableMetadata $cacheability = NULL,
  ): array {
    $results = [];
    $api_url = $this->getApiUrl();
    $appname = $this->getAppName();
    $timeout ??= $this->getTimeout();
    $cache_enabled = $cache_enabled && $this->isCacheEnabled();
    $failure_lifetime = $this->getFailureCacheLifetime();
    $verify_ssl = $this->verifySsl();

    // Initialize the result array and retrieve the data for the cached queries.
    $cache_ids = [];
    foreach ($queries as $index => $query) {
      $method = $query['method'] ?? 'POST';
      $payload = $query['payload'] ?? [];
      $refresh = !empty($query['refresh']);

      // Sanitize the query payload.
      if (is_array($payload)) {
        $payload = $this->sanitizePayload($payload);
      }

      // Update the query payload.
      $queries[$index]['payload'] = $payload;

      // Attempt to get the data from the cache.
      // FALSE marks a known failure (negative cache); strings are success
      // bodies.
      $results[$index] = NULL;
      if ($cache_enabled) {
        // Retrieve the cache id for the query.
        $cache_id = $this->getCacheIdFromPayload($query['resource'], $method, $payload);
        $cache_ids[$index] = $cache_id;
        // Attempt to retrieve the cached data for the query.
        $cache = $this->cacheBackend->get($cache_id);
        if (!$refresh && $cache !== FALSE) {
          if (is_string($cache->data)) {
            if ($decode) {
              // Leave NULL on invalid/corrupt entries so the query is
              // refetched.
              $results[$index] = $this->decodeApiJsonObject($cache->data);
            }
            else {
              $results[$index] = $cache->data;
            }
          }
          elseif ($cache->data === FALSE) {
            // Known failure: skip HTTP until the negative-cache entry expires.
            $results[$index] = FALSE;
          }
        }
      }
    }

    // Prepare the requests.
    $promises = [];
    foreach ($queries as $index => $query) {
      // Skip queries with cached data (success string/array or failure FALSE).
      if (isset($results[$index])) {
        continue;
      }

      $cache_id = $cache_ids[$index] ?? NULL;
      $resource = $query['resource'] ?? '';
      $method = $query['method'] ?? 'POST';
      $payload = $query['payload'] ?? [];

      $parameters = [
        'appname' => $appname,
      ];

      if ($method === 'GET') {
        // If the payload is a string, we assume, it is a query string.
        if (!is_array($payload)) {
          parse_str($payload, $parameters);
        }
        else {
          $parameters += $payload;
        }
      }
      else {
        // Encode the payload if it's not already.
        if (is_array($payload)) {
          $payload = json_encode($payload);

          // Skip the request if something is wrong with the payload.
          if ($payload === FALSE) {
            $results[$index] = FALSE;
            $this->cacheFailure($cache_id, $resource, $failure_lifetime);
            $this->getLogger()->error('[@request_id] Could not encode payload when requesting @url: @payload', [
              '@request_id' => $this->getQueryRequestId($query),
              '@url' => $api_url . '/' . $resource,
              '@payload' => strtr(print_r($query['payload'], TRUE), "\n", " "),
            ]);
            continue;
          }
        }

        // If appname is set in payload, update parameters accordingly.
        if (is_array($query['payload'] ?? []) && isset($query['payload']['appname'])) {
          $parameters['appname'] = $query['payload']['appname'];
        }
      }

      // Add request-id after GET payload merge so callers' payloads cannot
      // overwrite it, and it is never part of the POST body / cache key.
      $request_id = $this->getQueryRequestId($query);
      if ($request_id !== '-') {
        $parameters['request-id'] = $request_id;
      }

      $url = $api_url . '/' . $resource . '?' . http_build_query($parameters);
      $headers = $query['headers'] ?? [];

      try {
        $options = [
          'timeout' => $timeout,
          'connect_timeout' => $timeout,
          'verify' => $verify_ssl,
        ];
        if ($method === 'POST' || $method === 'PUT' || $method === 'PATCH') {
          $options['headers'] = ['Content-Type' => 'application/json'] + $headers;
          $options['body'] = $payload;
        }
        $promises[$index] = $this->httpClient->requestAsync($method, $url, $options);
      }
      catch (\Exception $exception) {
        $results[$index] = FALSE;
        $this->cacheFailure($cache_id, $resource, $failure_lifetime);
        $this->getLogger()->error('[@request_id] Exception while querying @url: @exception', [
          '@request_id' => $request_id,
          '@url' => $api_url . '/' . $resource,
          '@exception' => $exception->getMessage(),
        ]);
      }
    }

    // Execute the requests in parallel and retrieve and cache the response's
    // data. Cache the undecoded JSON body so decode TRUE/FALSE share one entry;
    // only store bodies that json_decode successfully. Failures may be stored
    // briefly as FALSE (negative cache).
    $promise_results = Utils::settle($promises)->wait();
    foreach ($promise_results as $index => $result) {
      $raw = NULL;
      $cache_id = $cache_ids[$index] ?? NULL;
      $resource = $queries[$index]['resource'] ?? '';
      $request_id = $this->getQueryRequestId($queries[$index]);

      // Parse the response in case of success.
      if ($result['state'] === 'fulfilled') {
        $response = $result['value'];

        // Retrieve the raw response's data.
        if ($response->getStatusCode() === 200) {
          $raw = (string) $response->getBody();
        }
        else {
          $this->getLogger()->notice('[@request_id] Unable to retrieve API data (code: @code) when requesting @url with payload @payload', [
            '@request_id' => $request_id,
            '@code' => $response->getStatusCode(),
            '@url' => $api_url . '/' . $resource,
            '@payload' => strtr(print_r($queries[$index]['payload'], TRUE), "\n", " "),
          ]);
        }
      }
      // Otherwise log the error.
      else {
        $this->getLogger()->notice('[@request_id] Unable to retrieve API data (@code: @reason) when requesting @url with payload @payload', [
          '@request_id' => $request_id,
          '@code' => $result['reason']->getCode(),
          '@reason' => $result['reason']->getMessage(),
          '@url' => $api_url . '/' . $resource,
          '@payload' => strtr(print_r($queries[$index]['payload'], TRUE), "\n", " "),
        ]);
      }

      if ($raw === NULL || $raw === '') {
        $results[$index] = FALSE;
        $this->cacheFailure($cache_id, $resource, $failure_lifetime);
        continue;
      }

      $decoded = $this->decodeApiJsonObject($raw);
      if ($decoded === NULL) {
        $this->getLogger()->notice('[@request_id] Unable to decode ReliefWeb API data for request @url with payload @payload', [
          '@request_id' => $request_id,
          '@url' => $api_url . '/' . $resource,
          '@payload' => strtr(print_r($queries[$index]['payload'], TRUE), "\n", " "),
        ]);
        $results[$index] = FALSE;
        $this->cacheFailure($cache_id, $resource, $failure_lifetime);
        continue;
      }

      // Cache valid JSON object bodies only.
      if ($cache_id !== NULL) {
        $tags = $this->getCacheTags($resource);
        $this->cacheBackend->set($cache_id, $raw, $this->getCacheExpiration(), $tags);
      }

      $results[$index] = $decode ? $decoded : $raw;
    }

    // Merge resource cache tags and max-age so callers can apply this to their
    // render arrays without re-checking. Set max-age once after the loop so a
    // later success cannot overwrite an earlier failure's max-age.
    if ($cacheability !== NULL) {
      $failed = FALSE;
      foreach ($queries as $index => $query) {
        if (!empty($query['resource'])) {
          $cacheability->addCacheTags($this->getCacheTags($query['resource']));
        }
        // Failures are NULL (unset) or FALSE (negative-cache / just failed).
        if (!isset($results[$index]) || $results[$index] === FALSE) {
          $failed = TRUE;
        }
      }
      if ($failed) {
        if ($failure_lifetime > 0) {
          $cacheability->addCacheTags([$this->getFailureCacheTag()]);
          $cacheability->setCacheMaxAge($failure_lifetime);
        }
        else {
          $cacheability->setCacheMaxAge(0);
        }
      }
    }

    // Callers expect NULL on failure, not the internal FALSE marker.
    foreach ($results as $index => $result) {
      if ($result === FALSE) {
        $results[$index] = NULL;
      }
    }

    return $results;
  }

  /**
   * {@inheritdoc}
   */
  public function buildSuggestApiUrl(
    string $resource,
    array $parameters = [],
  ): string {
    // Nginx injects appname, preset, profile, and slim.
    unset($parameters['appname'], $parameters['preset'], $parameters['profile'], $parameters['slim']);
    // Remove the search query. We will add it back with `%QUERY` as value
    // later so that it can be replaced with the appropriate query string
    // in the river filter UI for example.
    unset($parameters['query']['value']);
    if (isset($parameters['query']) && $parameters['query'] === []) {
      unset($parameters['query']);
    }
    if (empty($parameters['sort'])) {
      $parameters['sort'] = ['score:desc', 'name.collation_en:asc'];
    }

    $api_query = '?' . http_build_query($parameters);
    // '%QUERY' is added after the http_build_query so that it's not encoded
    // and appears as the query string value.
    $api_query .= '&' . rawurlencode('query[value]') . '=%QUERY';

    return '/api-suggest/' . $resource . $api_query;
  }

  /**
   * {@inheritdoc}
   */
  public function buildExternalApiUrl(
    string $resource,
    array $parameters = [],
  ): string {
    // We use a potentially different api url for the facets because it's
    // called from javascript. This is notably useful for dev/stage as the
    // reliefweb_api_url points to an interal url that cannot be used
    // client-side.
    $api_url = $this->getApiUrlExternal();

    // Defaults.
    if (empty($parameters['appname'])) {
      $parameters['appname'] = $this->getAppName();
    }
    if (empty($parameters['preset'])) {
      $parameters['preset'] = 'latest';
    }
    if (empty($parameters['profile'])) {
      $parameters['profile'] = 'list';
    }

    // No need to return extra data.
    $parameters['slim'] = 1;

    return $api_url . '/' . $resource . '?' . http_build_query($parameters);
  }

  /**
   * {@inheritdoc}
   */
  public function submitContent(
    string $resource,
    array $payload,
    array $headers,
    ?int $timeout = NULL,
  ): array {
    $api_url = $this->getApiUrl();
    $appname = $this->getAppName();
    $verify_ssl = $this->verifySsl();
    $timeout ??= $this->getTimeout();

    $url = rtrim($api_url) . '/' . ltrim($resource, '/');
    $url .= '?' . http_build_query(['appname' => $appname]);

    if (!isset($headers['X-RW-POST-API-KEY'])) {
      $this->getLogger()->error('Exception while submitting content for @url: @exception', [
        '@url' => $url,
        '@exception' => 'Missing API key.',
      ]);
      // @todo review this message.
      throw new \Exception('Missing API key.');
    }

    if (!isset($headers['X-RW-POST-API-PROVIDER'])) {
      $this->getLogger()->error('Exception while submitting content for @url: @exception', [
        '@url' => $url,
        '@exception' => 'Missing API provider.',
      ]);
      // @todo review this message.
      throw new \Exception('Missing API provider.');
    }

    $options = [
      'timeout' => $timeout,
      'connect_timeout' => $timeout,
      'verify' => $verify_ssl,
      'headers' => ['Content-Type' => 'application/json'] + $headers,
      'body' => json_encode($payload),
    ];

    try {
      $response = $this->httpClient->request('PUT', $url, options: $options);
    }
    catch (\Exception $exception) {
      $this->getLogger()->error('Exception while submitting content for @url: @exception', [
        '@url' => $url,
        '@exception' => $exception->getMessage(),
      ]);
      // @todo review this message, for example, check the type of exception
      // (timeout etc.).
      throw new \Exception('Exception while submitting content.');
    }

    $code = $response->getStatusCode();

    // Retrieve the raw response's data.
    if ($code === 200 || $code === 202) {
      $data = (string) $response->getBody();
    }
    else {
      $error = (string) $response->getBody();

      $this->getLogger()->error('Error while submitting content for @url (code @code): @error.', [
        '@url' => $url,
        '@code' => $code,
        '@error' => $error,
      ]);

      throw new \Exception(strtr('@code @error.', [
        '@code' => $code,
        '@error' => $error,
      ]), $code);
    }

    // Decode the data, skip if invalid.
    try {
      $data = json_decode($data, TRUE, 512, \JSON_THROW_ON_ERROR);
    }
    catch (\Exception $exception) {
      $this->getLogger()->error('Unable to decode POST API JSON schema for request @url.', [
        '@url' => $url,
      ]);
      throw new \Exception('Invalid response data.');
    }

    return [
      'code' => $code,
      'data' => $data,
    ];
  }

  /**
   * Retrieve a POST API JSON schema for a resource type.
   *
   * @param string $type
   *   Resource type.
   *
   * @return array|null
   *   Associative array with the `raw` JSON Schema string and the `decoded`
   *   version. NULL if the schema could not be retrieved or decoded.
   */
  protected function getPostApiJsonSchema(string $type): ?array {
    $cache_id = $this->getCacheNamespace() . ':post_api:schema:' . $type;
    $cache = $this->cacheBackend->get($cache_id);

    if (!isset($cache->data)) {
      $schema_file = $type . '.json';
      // Check if we can retrieve the POST API URL from the route provided
      // by the reliefweb_post_api module.
      try {
        $url = Url::fromRoute('reliefweb_post_api.schema', [
          'schema' => $schema_file,
        ], [
          'absolute' => TRUE,
        ])->toString();
      }
      // Otherwise retrieve it from the config.
      catch (\Exception $exception) {
        $url = $this->config()->get('post_api_schema_url');
        if (empty($url)) {
          throw new \Exception('Missing or invalid ReliefWeb POST API schema URL');
        }
        $url = rtrim($url, '/') . '/' . $schema_file;
      }

      $timeout = $this->getTimeout();

      try {
        $response = $this->httpClient->get($url, options: [
          'timeout' => $timeout,
          'connect_timeout' => $timeout,
        ]);
      }
      catch (\Exception $exception) {
        $this->getLogger()->error('Exception while querying @url: @exception', [
          '@url' => $url,
          '@exception' => $exception->getMessage(),
        ]);
        return NULL;
      }

      // Retrieve the raw response's data.
      if ($response->getStatusCode() === 200) {
        $data = (string) $response->getBody();
      }
      else {
        $this->getLogger()->error('Unable to retrieve POST API JSON schema (code: @code) for request @url.', [
          '@code' => $response->getStatusCode(),
          '@url' => $url,
        ]);
        return NULL;
      }

      // Decode the data, skip if invalid.
      try {
        $decoded = json_decode($data, TRUE, 512, \JSON_THROW_ON_ERROR);
      }
      catch (\Exception $exception) {
        $this->getLogger()->error('Unable to decode POST API JSON schema for request @url.', [
          '@url' => $url,
        ]);
        return NULL;
      }

      $schema = [
        'raw' => $data,
        'decoded' => $decoded,
      ];

      $this->cacheBackend->set($cache_id, $schema);
      return $schema;
    }

    return $cache->data;
  }

  /**
   * {@inheritdoc}
   */
  public function sanitizePayload(array $payload, bool $combine = FALSE): array {
    if (empty($payload)) {
      return [];
    }
    // Remove search value and fields if the value is empty.
    if (empty($payload['query']['value'])) {
      unset($payload['query']);
    }
    // Optimize the filter if any.
    if (isset($payload['filter'])) {
      $filter = $this->optimizeFilter($payload['filter'], $combine);

      if (!empty($filter)) {
        $payload['filter'] = $filter;
      }
      else {
        unset($payload['filter']);
      }
    }
    // Optimize the facet filters if any.
    if (isset($payload['facets'])) {
      foreach ($payload['facets'] as $key => $facet) {
        if (isset($facet['filter'])) {
          $filter = $this->optimizeFilter($facet['filter'], $combine);
          if (!empty($filter)) {
            $payload['facets'][$key]['filter'] = $filter;
          }
          else {
            unset($payload['facets'][$key]['filter']);
          }
        }
      }
    }
    return $payload;
  }

  /**
   * Optimize a filter, removing uncessary nested conditions.
   *
   * @param array $filter
   *   Filter following the API syntax.
   * @param bool $combine
   *   TRUE to optimize even more the filter by combining values when possible.
   *
   * @return array|null
   *   Optimized filter.
   */
  protected function optimizeFilter(array $filter, bool $combine = FALSE): ?array {
    if (isset($filter['conditions'])) {
      if (isset($filter['operator'])) {
        $filter['operator'] = strtoupper($filter['operator']);
      }

      foreach ($filter['conditions'] as $key => $condition) {
        $condition = $this->optimizeFilter($condition, $combine);
        if (isset($condition)) {
          $filter['conditions'][$key] = $condition;
        }
        else {
          unset($filter['conditions'][$key]);
        }
      }
      // @todo eventually check if it's worthy to optimize by combining
      // filters with same field and same negation inside a conditional filter.
      if (!empty($filter['conditions'])) {
        if ($combine) {
          $filter['conditions'] = $this->combineConditions($filter['conditions'], $filter['operator'] ?? NULL);
        }
        if (count($filter['conditions']) === 1) {
          $condition = reset($filter['conditions']);
          if (!empty($filter['negate'])) {
            $condition['negate'] = TRUE;
          }
          $filter = $condition;
        }
      }
      else {
        $filter = NULL;
      }
    }
    return !empty($filter) ? $filter : NULL;
  }

  /**
   * Combine simple filter conditions to shorten the filters.
   *
   * @param array $conditions
   *   Filter conditions.
   * @param string $operator
   *   Operator to join the conditions.
   *
   * @return array
   *   Combined and simplied filter conditions.
   */
  protected function combineConditions(array $conditions, string $operator = 'AND'): array {
    $operator = $operator ?: 'AND';
    $filters = [];
    $result = [];

    foreach ($conditions as $condition) {
      $field = $condition['field'] ?? NULL;
      $value = $condition['value'] ?? NULL;
      $condition_operator = $condition['operator'] ?? NULL;

      // Nested conditions - flatten the condition's conditions.
      if (!empty($condition['conditions'])) {
        $condition['conditions'] = $this->combineConditions($condition['conditions'], $condition_operator);
        $result[] = $condition;
      }
      // Existence filter - keep as is.
      elseif (is_null($value)) {
        $result[] = $condition;
      }
      // Range filter - keep as is.
      elseif (is_array($value) && (isset($value['from']) || isset($value['to']))) {
        $result[] = $condition;
      }
      // Different operator or negated condition - keep as is.
      elseif ((isset($condition_operator) && $condition_operator !== $operator) || !empty($condition['negate'])) {
        $result[] = $condition;
      }
      elseif (is_array($value)) {
        foreach ($value as $item) {
          $filters[$field][] = $item;
        }
      }
      else {
        $filters[$field][] = $value;
      }
    }

    foreach ($filters as $field => $values) {
      $filter = [
        'field' => $field,
      ];

      $value = array_unique($values);
      if (count($value) === 1) {
        $filter['value'] = reset($value);
      }
      else {
        $filter['value'] = $value;
        $filter['operator'] = $operator;
      }
      $result[] = $filter;
    }
    return $result;
  }

  /**
   * {@inheritdoc}
   */
  public function getNamespaceUuid(): string {
    /* The default namespace is the UUID generated with
     * Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_DNS), 'reliefweb.int')->toRfc4122(); */
    return '8e27a998-c362-5d1f-b152-d474e1d36af2';
  }

  /**
   * {@inheritdoc}
   */
  public static function updateApiUrls(array &$data): void {
    $request = \Drupal::request();
    $host = $request->getHost();
    $scheme = $request->getScheme();

    if ($host !== 'reliefweb.int') {
      $pattern = '#https?://[^/]+/#';
      $replacement = $scheme . '://' . $host . '/';

      foreach ($data as $key => $item) {
        if (is_string($item) && strpos($key, 'url') === 0) {
          $data[$key] = preg_replace($pattern, $replacement, $item);
        }
        elseif (is_array($item)) {
          static::updateApiUrls($data[$key]);
        }
      }
    }
  }

  /**
   * Get the ReliefWeb API URL.
   *
   * @return string
   *   ReliefWeb API URL.
   */
  protected function getApiUrl(): string {
    if (!isset($this->apiUrl)) {
      $api_url = $this->config()->get('api_url');
      if (empty($api_url) && !is_string($api_url)) {
        throw new \Exception('Missing or invalid ReliefWeb API URL');
      }
      $this->apiUrl = rtrim($api_url, '/');
    }
    return $this->apiUrl;
  }

  /**
   * Get the ReliefWeb API URL for client side requests.
   *
   * @return string
   *   ReliefWeb API URL.
   */
  protected function getApiUrlExternal(): string {
    if (!isset($this->apiUrlExternal)) {
      $api_url = $this->config()->get('api_url_external') ?: $this->getApiUrl();
      $this->apiUrlExternal = rtrim($api_url, '/');
    }
    return $this->apiUrlExternal;
  }

  /**
   * Get the appname parameter to use in the API queries.
   *
   * @return string
   *   Appname.
   */
  protected function getAppName(): string {
    if (!isset($this->appname)) {
      $this->appname = $this->config()->get('appname') ?:
                       $this->getRequestStack()->getCurrentRequest()->getHttpHost();
    }
    return $this->appname;
  }

  /**
   * Get the request-id prefix to use in the API queries.
   *
   * @return string
   *   Request ID prefix.
   */
  protected function getRequestIdPrefix(): string {
    return $this->config()->get('request_id_prefix') ?: 'rw';
  }

  /**
   * Get the full request-id for a query, for URL params and log messages.
   *
   * @param array $query
   *   Query definition that may contain a request_id suffix.
   *
   * @return string
   *   Prefixed request-id, or '-' when unset.
   */
  protected function getQueryRequestId(array $query): string {
    if (!empty($query['request_id']) && is_string($query['request_id'])) {
      return $this->getRequestIdPrefix() . '.' . $query['request_id'];
    }
    return '-';
  }

  /**
   * Check if certificate verification is enabled.
   *
   * @return bool
   *   TRUE to verify the certificate.
   */
  public function verifySsl(): bool {
    if (!isset($this->verifySsl)) {
      $this->verifySsl = $this->config()->get('verify_ssl') ?: TRUE;
    }
    return $this->verifySsl;
  }

  /**
   * Decode a ReliefWeb API JSON object body.
   *
   * @param string $raw
   *   Raw response body.
   *
   * @return array|null
   *   Associative array when the body is a JSON object, NULL otherwise.
   */
  protected function decodeApiJsonObject(string $raw): ?array {
    try {
      $decoded = json_decode($raw, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $exception) {
      return NULL;
    }

    // Callers expect an object payload (data, totalCount, etc.), not a list
    // or scalar. json_decode('{}', TRUE) becomes [] which array_is_list treats
    // as a list and is also rejected, which is fine for this API.
    if (!is_array($decoded) || array_is_list($decoded)) {
      return NULL;
    }

    return $decoded;
  }

  /**
   * Get whether caching is enabled or not.
   *
   * @var bool
   *   TRUE if caching is enabled.
   */
  protected function isCacheEnabled(): bool {
    if (!isset($this->cacheEnabled)) {
      $this->cacheEnabled = $this->config()->get('cache_enabled');
    }
    return $this->cacheEnabled;
  }

  /**
   * Get the request timeout in seconds.
   *
   * @return int
   *   Timeout from reliefweb_api.settings:timeout, falling back to 5.
   */
  protected function getTimeout(): int {
    if (!isset($this->requestTimeout)) {
      $timeout = (int) ($this->config()->get('timeout') ?? 5);
      $this->requestTimeout = $timeout > 0 ? $timeout : 5;
    }
    return $this->requestTimeout;
  }

  /**
   * Get the cache lifetime in seconds.
   *
   * @return int
   *   Cache lifetime.
   */
  protected function getCacheLifetime(): int {
    if (!isset($this->cacheLifetime)) {
      $this->cacheLifetime = (int) ($this->config()->get('cache_lifetime') ?? 0);
    }
    return $this->cacheLifetime;
  }

  /**
   * Get how long to cache failed queries before retrying.
   *
   * @return int
   *   Failure cache lifetime in seconds; 0 disables negative caching.
   */
  protected function getFailureCacheLifetime(): int {
    if (!isset($this->failureCacheLifetime)) {
      $this->failureCacheLifetime = (int) ($this->config()->get('failure_cache_lifetime') ?? 60);
    }
    return $this->failureCacheLifetime;
  }

  /**
   * Get the cache expiration date.
   *
   * @return int
   *   Cache expiration.
   */
  protected function getCacheExpiration(): int {
    if ($this->getCacheLifetime() > 0) {
      return $this->time->getRequestTime() + $this->getCacheLifetime();
    }
    return CacheBackendInterface::CACHE_PERMANENT;
  }

  /**
   * Mark a failed query to avoid immediate retries.
   *
   * @param string|null $cache_id
   *   Cache ID for the query, or NULL when caching is disabled.
   * @param string $resource
   *   API resource for cache tags.
   * @param int $failure_lifetime
   *   How long to remember the failure; zero disables negative caching.
   */
  protected function cacheFailure(?string $cache_id, string $resource, int $failure_lifetime): void {
    if ($cache_id === NULL || $failure_lifetime <= 0) {
      return;
    }
    $tags = $resource !== '' ? $this->getCacheTags($resource) : [];
    // Also tag with the failure marker so invalidating it clears both
    // degraded pages and these API-bin negative-cache entries.
    $tags[] = $this->getFailureCacheTag();
    $this->cacheBackend->set(
      $cache_id,
      FALSE,
      $this->time->getRequestTime() + $failure_lifetime,
      $tags,
    );
  }

  /**
   * Cache tag for failed API queries and pages that embedded them.
   *
   * Used on API-bin negative-cache entries and bubbled page cacheability so
   * invalidating it clears both layers.
   *
   * @return string
   *   Failure cache tag.
   */
  protected function getFailureCacheTag(): string {
    return $this->getCacheNamespace() . ':failure';
  }

  /**
   * Determine the cache id of an API query.
   *
   * @param string $resource
   *   API resource.
   * @param string $method
   *   API request method.
   * @param array|string|null $payload
   *   API payload.
   *
   * @return string
   *   Cache id.
   */
  protected function getCacheIdFromPayload(string $resource, string $method, array|string|null $payload): string {
    $hash = hash('sha256', serialize($payload ?? ''));
    return $this->getCacheNamespace() . ':queries:' . $resource . ':' . $method . ':' . $hash;
  }

  /**
   * Determine the cache tags of an API query's resource.
   *
   * @param string $resource
   *   API resource.
   *
   * @return array
   *   Cache tags.
   */
  protected function getCacheTags(string $resource): array {
    // @todo review what tags would make sense.
    $tags = $this->cacheTags[$resource] ?? [];
    $tags[] = $this->getCacheNamespace() . ':' . $resource;

    // We also always invalidate the cached queries when a term is changed
    // because many different entities may reference the updated term.
    //
    // @todo we could try to go through the list of entities, see which
    // vocabularies they reference and add tags for them only but it's probably
    // not worthy.
    $tags[] = 'taxonomy_term_list';
    return $tags;
  }

  /**
   * Get the namespace for the cache Ids.
   *
   * @return string
   *   Namespace.
   */
  protected function getCacheNamespace(): string {
    if (!isset($this->cacheNamespace)) {
      $this->cacheNamespace = $this->config()->get('cache_namespace') ?: 'reliefweb:api';
    }
    return $this->cacheNamespace;
  }

  /**
   * Get the module configuration.
   *
   * @param string $name
   *   Config name.
   *
   * @return \Drupal\Core\Config\ImmutableConfig
   *   The module configuration.
   */
  protected function config(string $name = 'reliefweb_api.settings'): ImmutableConfig {
    return $this->configFactory->get($name);
  }

  /**
   * Get the module logger.
   *
   * @param string $channel
   *   Logger channel. Defaults to `ocha_reliefweb`.
   *
   * @return \Psr\Log\LoggerInterface
   *   Logger.
   */
  protected function getLogger(string $channel = 'reliefweb_api'): LoggerInterface {
    return $this->loggerFactory->get($channel);
  }

  /**
   * Get the request stack.
   *
   * @return \Symfony\Component\HttpFoundation\RequestStack
   *   The request stack.
   */
  protected function getRequestStack(): RequestStack {
    return $this->requestStack;
  }

}
