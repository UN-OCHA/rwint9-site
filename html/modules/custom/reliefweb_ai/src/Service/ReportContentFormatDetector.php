<?php

declare(strict_types=1);

namespace Drupal\reliefweb_ai\Service;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\image\ImageStyleInterface;
use Drupal\reliefweb_ai\Dto\ReportContentFormatDetectionResult;
use Drupal\reliefweb_ai\Enum\ContentFormatDetectionSource;
use Drupal\reliefweb_ai\Enum\ContentFormatTermKey;
use Drupal\reliefweb_files\Plugin\Field\FieldType\ReliefWebFile;
use Drupal\reliefweb_ocha_ai_helper\Dto\ContentFormatClassifyRequest;
use Drupal\reliefweb_ocha_ai_helper\Dto\ContentFormatClassifyResponse;
use Drupal\reliefweb_ocha_ai_helper\Exception\OchaAiHelperRequestException;
use Drupal\reliefweb_ocha_ai_helper\Service\OchaAiHelperClient;
use Drupal\reliefweb_revisions\EntityRevisionedInterface;
use Drupal\reliefweb_utility\Helpers\UnDocumentSymbolHelper;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Detects and sets report content format after classification.
 */
class ReportContentFormatDetector {

  /**
   * Cache ID for content_format vocabulary term IDs.
   */
  public const CONTENT_FORMAT_TIDS_CID = 'reliefweb_ai:content_format_tids';

  /**
   * Verified content format term IDs keyed by ContentFormatTermKey value.
   *
   * NULL means not yet resolved; missing/invalid IDs are omitted.
   *
   * @var array<string, int>|null
   */
  private ?array $verifiedContentFormatTermIds = NULL;

  /**
   * Whether missing taxonomy term IDs have already been logged.
   */
  private bool $loggedMissingTermIds = FALSE;

  /**
   * Short miss reason for the latest resolveContentFormat() cascade.
   */
  private ?string $cascadeMissDetail = NULL;

  /**
   * When TRUE, keep the classifier format (helper outage escape hatch).
   */
  private bool $preserveClassifier = FALSE;

  /**
   * Constructs a ReportContentFormatDetector.
   *
   * @param \Drupal\reliefweb_ai\Service\ReportAttachmentTextStore $attachmentTextStore
   *   Request-scoped attachment text cache.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   Config factory.
   * @param \Drupal\Core\Database\Connection $database
   *   Database connection used to load content_format term IDs.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   Cache backend for content_format term IDs.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   Entity type manager (image styles).
   * @param \Drupal\Core\File\FileSystemInterface $fileSystem
   *   File system helper for derivative realpaths.
   * @param \Drupal\reliefweb_ai\Service\ReportSourceFormatHistory $sourceFormatHistory
   *   Source content-format history helper.
   * @param \Psr\Log\LoggerInterface $logger
   *   Logger channel.
   * @param \Drupal\reliefweb_ocha_ai_helper\Service\OchaAiHelperClient|null $ochaAiHelper
   *   Shared ocha_ai_helper HTTP client (NULL when the helper module is not
   *   enabled yet).
   */
  public function __construct(
    protected readonly ReportAttachmentTextStore $attachmentTextStore,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly Connection $database,
    protected readonly CacheBackendInterface $cache,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly FileSystemInterface $fileSystem,
    protected readonly ReportSourceFormatHistory $sourceFormatHistory,
    #[Autowire(service: 'logger.channel.reliefweb_ai')]
    protected readonly LoggerInterface $logger,
    protected readonly ?OchaAiHelperClient $ochaAiHelper = NULL,
  ) {}

  /**
   * Build a short note describing how format was resolved for simulation UI.
   *
   * @param \Drupal\reliefweb_ai\Dto\ReportContentFormatDetectionResult $outcome
   *   Format resolution outcome.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   Inline note shown next to the simulated content format value.
   */
  public static function formatSimulationNote(ReportContentFormatDetectionResult $outcome): TranslatableMarkup {
    return $outcome->formatSimulationNote();
  }

  /**
   * Update the content format field when a high-confidence heuristic hits.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity being classified.
   *
   * @return array|null
   *   An array with field_content_format if updated, or NULL.
   */
  public function updateContentFormat(FieldableEntityInterface $entity): ?array {
    if (!$entity->hasField('field_content_format')) {
      return NULL;
    }

    $outcome = $this->resolveContentFormat($entity);
    if (!$outcome->shouldApply()) {
      return NULL;
    }

    $current = $entity->get('field_content_format')->target_id ?? NULL;
    // No strict equality: term IDs may be numeric strings or integers.
    if ($outcome->termId != $current) {
      $entity->set('field_content_format', $outcome->termId);
      if ($entity instanceof EntityRevisionedInterface) {
        $entity->updateRevisionLogMessage($outcome->formatRevisionLogMessage());
      }
      return ['field_content_format'];
    }

    return NULL;
  }

  /**
   * Resolve content format via the heuristic cascade.
   *
   * Order: UN symbol → title keywords → no-file News → title-image classify →
   * source history → Other. Helper outage preserves the classifier (None).
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity being classified.
   *
   * @return \Drupal\reliefweb_ai\Dto\ReportContentFormatDetectionResult
   *   Resolution outcome (apply via shouldApply()).
   */
  public function resolveContentFormat(FieldableEntityInterface $entity): ReportContentFormatDetectionResult {
    $this->cascadeMissDetail = NULL;
    $this->preserveClassifier = FALSE;

    $hit = $this->detectUnDocument($entity);
    if ($hit !== NULL) {
      return $hit;
    }

    $hit = $this->detectTitleKeywords($entity);
    if ($hit !== NULL) {
      return $hit;
    }

    if ($this->hasNoFile($entity)) {
      return $this->buildTermKeyResult(
        ContentFormatTermKey::NewsAndPressRelease,
        ContentFormatDetectionSource::NoFileDefault,
      ) ?? $this->buildNoneResult();
    }

    $hit = $this->detectTitleImageFormat($entity);
    if ($hit !== NULL) {
      return $hit;
    }

    if ($this->preserveClassifier) {
      return $this->buildNoneResult();
    }

    $hit = $this->detectSourceHistory($entity);
    if ($hit !== NULL) {
      return $hit;
    }

    return $this->buildTermKeyResult(
      ContentFormatTermKey::Other,
      ContentFormatDetectionSource::OtherDefault,
    ) ?? $this->buildNoneResult();
  }

  /**
   * Detect UN Document from title or PDF page-1 header symbols.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity being classified.
   *
   * @return \Drupal\reliefweb_ai\Dto\ReportContentFormatDetectionResult|null
   *   UN Document result when a symbol is found, otherwise NULL.
   */
  public function detectUnDocument(FieldableEntityInterface $entity): ?ReportContentFormatDetectionResult {
    $term_id = $this->getContentFormatTermId(ContentFormatTermKey::UnDocument);
    if ($term_id === NULL) {
      // Missing IDs are logged once in getVerifiedContentFormatTermIds().
      return NULL;
    }

    $title_symbols = UnDocumentSymbolHelper::findInText((string) $entity->label());
    if ($title_symbols !== []) {
      return new ReportContentFormatDetectionResult(
        termId: $term_id,
        source: ContentFormatDetectionSource::UnSymbol,
        matchedSymbol: $title_symbols[0],
      );
    }

    if (!$entity->hasField('field_file') || $entity->get('field_file')->isEmpty()) {
      return NULL;
    }

    foreach ($entity->get('field_file') as $item) {
      if (!$item instanceof ReliefWebFile) {
        continue;
      }

      $pages = $this->attachmentTextStore->getSpans($item, 1, 1);
      $spans = $pages[0] ?? [];
      if ($spans === []) {
        continue;
      }

      $symbols = UnDocumentSymbolHelper::findInPageSpans(
        $spans,
        UnDocumentSymbolHelper::DEFAULT_HEADER_LINES,
      );
      if ($symbols !== []) {
        return new ReportContentFormatDetectionResult(
          termId: $term_id,
          source: ContentFormatDetectionSource::UnSymbol,
          matchedSymbol: $symbols[0],
        );
      }
    }

    return NULL;
  }

  /**
   * Detect format from ordered title keyword overrides.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity being classified.
   *
   * @return \Drupal\reliefweb_ai\Dto\ReportContentFormatDetectionResult|null
   *   Result when a configured pattern matches the title.
   */
  public function detectTitleKeywords(FieldableEntityInterface $entity): ?ReportContentFormatDetectionResult {
    $title = mb_strtolower((string) $entity->label());
    if ($title === '') {
      return NULL;
    }

    $list_key = $this->hasNoFile($entity) ? 'no_file' : 'with_file';
    $patterns = $this->getTitleKeywordPatterns($list_key);
    foreach ($patterns as $entry) {
      $pattern = mb_strtolower($entry['pattern']);
      if ($pattern === '' || !str_contains($title, $pattern)) {
        continue;
      }

      $term_key = ContentFormatTermKey::tryFrom($entry['format']);
      if ($term_key === NULL) {
        $this->logger->warning('Title keyword pattern "@pattern" has unknown format "@format".', [
          '@pattern' => $entry['pattern'],
          '@format' => $entry['format'],
        ]);
        continue;
      }

      $term_id = $this->getContentFormatTermId($term_key);
      if ($term_id === NULL) {
        $this->logger->warning('Title keyword format term missing for @key.', [
          '@key' => $term_key->value,
        ]);
        continue;
      }

      return new ReportContentFormatDetectionResult(
        termId: $term_id,
        source: ContentFormatDetectionSource::TitleKeyword,
        detail: $entry['pattern'],
      );
    }

    return NULL;
  }

  /**
   * Detect format from the primary source's recent published distribution.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity being classified.
   *
   * @return \Drupal\reliefweb_ai\Dto\ReportContentFormatDetectionResult|null
   *   Result when a dominant format exists for the first field_source.
   */
  public function detectSourceHistory(FieldableEntityInterface $entity): ?ReportContentFormatDetectionResult {
    $source_tid = $this->getPrimarySourceTid($entity);
    if ($source_tid === NULL) {
      $this->setMissDetail('no source');
      return NULL;
    }

    $history = $this->sourceFormatHistory->getDominantFormat(
      $source_tid,
      $this->getVerifiedContentFormatTermIds(),
    );
    if ($history === NULL) {
      $this->setMissDetail('no dominant source format');
      return NULL;
    }

    $term_id = $this->getContentFormatTermId($history->termKey);
    if ($term_id === NULL) {
      $this->setMissDetail('history term missing: ' . $history->termKey->value);
      return NULL;
    }

    $share_pct = (int) round($history->share * 100);
    return new ReportContentFormatDetectionResult(
      termId: $term_id,
      source: ContentFormatDetectionSource::SourceHistory,
      detail: $history->termKey->value . ' ' . $share_pct . '% n=' . $history->sampleSize,
    );
  }

  /**
   * Detect format via ocha_ai_helper title-image-fusion on PDF preview.
   *
   * Helper outage sets preserveClassifier so the cascade keeps the classifier.
   * Soft misses (no preview, unknown label, etc.) fall through to history or
   * Other.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity being classified.
   *
   * @return \Drupal\reliefweb_ai\Dto\ReportContentFormatDetectionResult|null
   *   Result when a known format label is returned (argmax; no probability
   *   veto).
   */
  public function detectTitleImageFormat(FieldableEntityInterface $entity): ?ReportContentFormatDetectionResult {
    if (!$entity->hasField('field_file') || $entity->get('field_file')->isEmpty()) {
      $this->setMissDetail('no file');
      return NULL;
    }

    if ($this->ochaAiHelper === NULL) {
      $this->logger->warning('Title-image format classify skipped: reliefweb_ocha_ai_helper is not available.');
      $this->markHelperOutage('helper outage');
      return NULL;
    }

    if (!$this->ochaAiHelper->isConfigured()) {
      $this->logger->warning('Title-image format classify skipped: ocha_ai_helper base_url is empty.');
      $this->markHelperOutage('helper outage');
      return NULL;
    }

    $settings = $this->getTitleImageClassifySettings();
    $title = (string) $entity->label();
    $saw_previewable = FALSE;
    $saw_preview_failure = FALSE;

    foreach ($entity->get('field_file') as $item) {
      if (!$item instanceof ReliefWebFile || !$item->canHaveGeneratedPreview()) {
        continue;
      }
      $saw_previewable = TRUE;

      $image_path = $this->ensureLargePreviewPath($item, $settings['image_style']);
      if ($image_path === NULL) {
        $saw_preview_failure = TRUE;
        continue;
      }

      // Field API may return page_count as a numeric string.
      $pagecount = $item->hasPageCount() ? (int) $item->getPageCount() : NULL;
      $response = $this->callTitleImageClassify(
        $title,
        $pagecount,
        $image_path,
        $settings['timeout'],
      );
      if ($this->preserveClassifier) {
        return NULL;
      }
      if ($response === NULL) {
        $this->setMissDetail('classify failed');
        continue;
      }

      $label_enum = $response->labelEnum();
      if ($label_enum === NULL) {
        $this->logger->notice('Title-image format classify returned unknown label @label.', [
          '@label' => $response->label,
        ]);
        $this->setMissDetail('unknown label: ' . $response->label);
        return NULL;
      }

      $term_key = ContentFormatTermKey::fromLabel($label_enum);
      $term_id = $this->getContentFormatTermId($term_key);
      if ($term_id === NULL) {
        $this->logger->warning('Title-image format classify term missing for @key (@label).', [
          '@key' => $term_key->value,
          '@label' => $response->label,
        ]);
        $this->setMissDetail('term missing: ' . $term_key->value);
        return NULL;
      }

      // Top probability is a relative share among formats, not abstain
      // confidence.
      // Apply argmax when the label maps; do not surface the score in
      // UI/revision since it's not a confidence score.
      return new ReportContentFormatDetectionResult(
        termId: $term_id,
        source: ContentFormatDetectionSource::TitleImage,
        detail: $response->label,
      );
    }

    if (!$saw_previewable) {
      $this->logger->notice('Title-image format classify skipped: no previewable PDF.');
      $this->setMissDetail('no previewable file');
    }
    elseif ($saw_preview_failure) {
      $this->setMissDetail('no preview');
    }

    return NULL;
  }

  /**
   * Ensure a PDF preview exists and return the large derivative local path.
   *
   * @param \Drupal\reliefweb_files\Plugin\Field\FieldType\ReliefWebFile $item
   *   PDF attachment field item.
   * @param string $image_style_id
   *   Image style machine name (e.g. large).
   *
   * @return string|null
   *   Absolute local path to the derivative image, or NULL on failure.
   */
  protected function ensureLargePreviewPath(ReliefWebFile $item, string $image_style_id): ?string {
    try {
      if ($item->getPreviewPage() < 1) {
        $item->get('preview_page')->setValue(1);
      }

      $preview = $item->getPreview(TRUE);
      if ($preview === NULL) {
        $this->logger->notice('Title-image format classify: PDF preview could not be generated.');
        return NULL;
      }

      $source_uri = $preview->getFileUri();
      if ($source_uri === '' || !is_string($source_uri)) {
        $this->logger->warning('Title-image format classify: preview file URI missing.');
        return NULL;
      }

      $style = $this->loadImageStyle($image_style_id);
      if ($style === NULL) {
        $this->logger->warning('Title-image format classify: image style @style missing.', [
          '@style' => $image_style_id,
        ]);
        return NULL;
      }

      $derivative_uri = $style->buildUri($source_uri);
      if (!file_exists($derivative_uri) && !$style->createDerivative($source_uri, $derivative_uri)) {
        $this->logger->warning('Unable to create @style derivative for preview @uri.', [
          '@style' => $image_style_id,
          '@uri' => $source_uri,
        ]);
        return NULL;
      }

      $realpath = $this->fileSystem->realpath($derivative_uri);
      if ($realpath === FALSE || $realpath === '' || !is_readable($realpath)) {
        $this->logger->warning('Title-image format classify: @style derivative unreadable for @uri.', [
          '@style' => $image_style_id,
          '@uri' => $source_uri,
        ]);
        return NULL;
      }

      return $realpath;
    }
    catch (\Throwable $exception) {
      $this->logger->warning('Failed ensuring large preview for title-image classify: @message', [
        '@message' => $exception->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * Call ocha_ai_helper content/format/classify (JSON + image_base64).
   *
   * @param string $title
   *   Report title.
   * @param int|null $pagecount
   *   Attachment page count, or NULL when unknown.
   * @param string $image_path
   *   Absolute path to the preview derivative image.
   * @param float $timeout
   *   HTTP timeout seconds.
   *
   * @return \Drupal\reliefweb_ocha_ai_helper\Dto\ContentFormatClassifyResponse|null
   *   Typed classify response, or NULL on failure.
   */
  protected function callTitleImageClassify(
    string $title,
    ?int $pagecount,
    string $image_path,
    float $timeout,
  ): ?ContentFormatClassifyResponse {
    $image_bytes = @file_get_contents($image_path);
    if ($image_bytes === FALSE || $image_bytes === '') {
      $this->logger->warning('Title-image format classify: unable to read preview @path.', [
        '@path' => $image_path,
      ]);
      return NULL;
    }

    $request = new ContentFormatClassifyRequest(
      title: $title,
      imageBase64: base64_encode($image_bytes),
      pagecount: $pagecount,
    );

    if ($this->ochaAiHelper === NULL) {
      $this->markHelperOutage('helper outage');
      return NULL;
    }

    try {
      return $this->ochaAiHelper->classifyContentFormat($request, $timeout);
    }
    catch (OchaAiHelperRequestException $exception) {
      $this->logger->warning('Title-image format classify request failed: @message', [
        '@message' => $exception->getMessage(),
      ]);
      $this->markHelperOutage('helper outage');
      return NULL;
    }
    catch (\Throwable $exception) {
      $this->logger->warning('Title-image format classify unexpected failure: @message', [
        '@message' => $exception->getMessage(),
      ]);
      $this->markHelperOutage('helper outage');
      return NULL;
    }
  }

  /**
   * Load an image style entity.
   *
   * @param string $image_style_id
   *   Image style ID.
   *
   * @return \Drupal\image\ImageStyleInterface|null
   *   Image style, or NULL if missing.
   */
  protected function loadImageStyle(string $image_style_id): ?ImageStyleInterface {
    if ($image_style_id === '') {
      return NULL;
    }
    $style = $this->entityTypeManager->getStorage('image_style')->load($image_style_id);
    return $style instanceof ImageStyleInterface ? $style : NULL;
  }

  /**
   * Read title-image classify settings from config with defaults.
   *
   * @return array{timeout: float, image_style: string}
   *   Normalized settings.
   */
  protected function getTitleImageClassifySettings(): array {
    $configured = $this->configFactory
      ->get('reliefweb_ai.settings')
      ->get('content_format_detection.title_image_classify');
    if (!is_array($configured)) {
      $configured = [];
    }

    $timeout = isset($configured['timeout'])
      ? (float) $configured['timeout']
      : ($this->ochaAiHelper?->getDefaultTimeout() ?? 30.0);

    return [
      'timeout' => max(1.0, $timeout),
      'image_style' => (string) ($configured['image_style'] ?? 'large'),
    ];
  }

  /**
   * Read ordered title keyword patterns for a list key.
   *
   * @param string $list_key
   *   Either "no_file" or "with_file".
   *
   * @return list<array{pattern: string, format: string}>
   *   Normalized pattern entries.
   */
  protected function getTitleKeywordPatterns(string $list_key): array {
    $configured = $this->configFactory
      ->get('reliefweb_ai.settings')
      ->get('content_format_detection.title_keywords.' . $list_key);
    if (!is_array($configured)) {
      return [];
    }

    $patterns = [];
    foreach ($configured as $entry) {
      if (!is_array($entry)) {
        continue;
      }
      $pattern = trim((string) ($entry['pattern'] ?? ''));
      $format = trim((string) ($entry['format'] ?? ''));
      if ($pattern === '' || $format === '') {
        continue;
      }
      $patterns[] = [
        'pattern' => $pattern,
        'format' => $format,
      ];
    }

    return $patterns;
  }

  /**
   * Whether the entity has no attachment file.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   Entity being classified.
   *
   * @return bool
   *   TRUE when field_file is missing or empty.
   */
  protected function hasNoFile(FieldableEntityInterface $entity): bool {
    return !$entity->hasField('field_file') || $entity->get('field_file')->isEmpty();
  }

  /**
   * First field_source target ID (delta 0), if present.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   Entity being classified.
   *
   * @return int|null
   *   Source tid, or NULL when missing.
   */
  protected function getPrimarySourceTid(FieldableEntityInterface $entity): ?int {
    if (!$entity->hasField('field_source') || $entity->get('field_source')->isEmpty()) {
      return NULL;
    }

    $item = $entity->get('field_source')->first();
    if ($item === NULL) {
      return NULL;
    }

    $tid = $item->target_id ?? NULL;
    if (!is_int($tid) && !(is_string($tid) && ctype_digit($tid))) {
      return NULL;
    }
    $tid = (int) $tid;
    return $tid > 0 ? $tid : NULL;
  }

  /**
   * Build a result for a verified content-format term key.
   *
   * @param \Drupal\reliefweb_ai\Enum\ContentFormatTermKey $term_key
   *   Term key to apply.
   * @param \Drupal\reliefweb_ai\Enum\ContentFormatDetectionSource $source
   *   Detection source.
   * @param string|null $detail
   *   Optional detail for messaging.
   *
   * @return \Drupal\reliefweb_ai\Dto\ReportContentFormatDetectionResult|null
   *   Result, or NULL when the term ID is missing.
   */
  protected function buildTermKeyResult(
    ContentFormatTermKey $term_key,
    ContentFormatDetectionSource $source,
    ?string $detail = NULL,
  ): ?ReportContentFormatDetectionResult {
    $term_id = $this->getContentFormatTermId($term_key);
    if ($term_id === NULL) {
      $this->setMissDetail('term missing: ' . $term_key->value);
      return NULL;
    }

    return new ReportContentFormatDetectionResult(
      termId: $term_id,
      source: $source,
      detail: $detail,
    );
  }

  /**
   * Build a None (keep classifier) outcome using the current miss detail.
   *
   * @return \Drupal\reliefweb_ai\Dto\ReportContentFormatDetectionResult
   *   None outcome.
   */
  protected function buildNoneResult(): ReportContentFormatDetectionResult {
    return new ReportContentFormatDetectionResult(
      termId: NULL,
      source: ContentFormatDetectionSource::None,
      detail: $this->cascadeMissDetail,
    );
  }

  /**
   * Resolve a configured content format term ID after DB verification.
   *
   * @param \Drupal\reliefweb_ai\Enum\ContentFormatTermKey $key
   *   Key under content_format_detection.term_ids.
   *
   * @return int|null
   *   Verified term ID, or NULL when missing from config or taxonomy.
   */
  protected function getContentFormatTermId(ContentFormatTermKey $key): ?int {
    $verified = $this->getVerifiedContentFormatTermIds();
    return $verified[$key->value] ?? NULL;
  }

  /**
   * Load configured content format term IDs and keep those present in taxonomy.
   *
   * @return array<string, int>
   *   Verified term IDs keyed by config key.
   */
  protected function getVerifiedContentFormatTermIds(): array {
    if ($this->verifiedContentFormatTermIds !== NULL) {
      return $this->verifiedContentFormatTermIds;
    }

    $configured = $this->configFactory
      ->get('reliefweb_ai.settings')
      ->get('content_format_detection.term_ids');
    if (!is_array($configured) || $configured === []) {
      $this->logger->warning('content_format_detection.term_ids is empty.');
      return $this->verifiedContentFormatTermIds = [];
    }

    $existing = $this->getContentFormatTermIdSet();
    $verified = [];
    $dropped = [];
    foreach ($configured as $key => $tid) {
      if (!is_string($key) || $key === '') {
        continue;
      }
      if (!is_int($tid) && !(is_string($tid) && ctype_digit($tid))) {
        $dropped[] = $key;
        continue;
      }
      $tid = (int) $tid;
      if ($tid > 0 && isset($existing[$tid])) {
        $verified[$key] = $tid;
      }
      else {
        $dropped[] = $key;
      }
    }

    if ($dropped !== [] && !$this->loggedMissingTermIds) {
      $this->loggedMissingTermIds = TRUE;
      $this->logger->warning('Content format term IDs missing from taxonomy: @keys.', [
        '@keys' => implode(', ', $dropped),
      ]);
    }

    return $this->verifiedContentFormatTermIds = $verified;
  }

  /**
   * Load content_format term IDs, cached until the vocabulary changes.
   *
   * @return array<int, true>
   *   Existing content_format term IDs as a set.
   */
  protected function getContentFormatTermIdSet(): array {
    $cached = $this->cache->get(self::CONTENT_FORMAT_TIDS_CID);
    if ($cached !== FALSE && is_array($cached->data)) {
      return $cached->data;
    }

    $tids = $this->database
      ->select('taxonomy_term_field_data', 't')
      ->fields('t', ['tid'])
      ->condition('t.vid', 'content_format')
      ->execute()
      ?->fetchCol() ?? [];

    $set = [];
    foreach ($tids as $tid) {
      $tid = (int) $tid;
      if ($tid > 0) {
        $set[$tid] = TRUE;
      }
    }

    $this->cache->set(
      self::CONTENT_FORMAT_TIDS_CID,
      $set,
      Cache::PERMANENT,
      ['taxonomy_term_list:content_format'],
    );

    return $set;
  }

  /**
   * Mark helper outage so the cascade preserves the classifier.
   *
   * @param string $detail
   *   Short reason shown in simulation notes.
   */
  protected function markHelperOutage(string $detail): void {
    $this->preserveClassifier = TRUE;
    $this->setMissDetail($detail);
  }

  /**
   * Record a miss detail for the current resolve cascade (first wins).
   *
   * @param string $detail
   *   Short reason shown in simulation notes.
   */
  private function setMissDetail(string $detail): void {
    if ($this->cascadeMissDetail === NULL || $this->cascadeMissDetail === '') {
      $this->cascadeMissDetail = $detail;
    }
  }

}
