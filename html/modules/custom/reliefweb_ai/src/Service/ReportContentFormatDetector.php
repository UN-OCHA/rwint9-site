<?php

declare(strict_types=1);

namespace Drupal\reliefweb_ai\Service;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\reliefweb_ai\Dto\ReportContentFormatDetectionResult;
use Drupal\reliefweb_ai\Enum\ContentFormatDetectionSource;
use Drupal\reliefweb_files\Plugin\Field\FieldType\ReliefWebFile;
use Drupal\reliefweb_revisions\EntityRevisionedInterface;
use Drupal\reliefweb_utility\Helpers\UnDocumentSymbolHelper;

/**
 * Detects and sets report content format after classification.
 */
class ReportContentFormatDetector {

  /**
   * Config key for the UN Document content format term ID.
   */
  public const TERM_ID_KEY_UN_DOCUMENT = 'un_document';

  /**
   * Cache ID for content_format vocabulary term IDs.
   */
  public const CONTENT_FORMAT_TIDS_CID = 'reliefweb_ai:content_format_tids';

  /**
   * Verified content format term IDs keyed by config key.
   *
   * NULL means not yet resolved; missing/invalid IDs are omitted.
   *
   * @var array<string, int>|null
   */
  private ?array $verifiedContentFormatTermIds = NULL;

  /**
   * Constructs a ReportContentFormatDetector.
   *
   * @param \Drupal\reliefweb_ai\Service\ReportAttachmentTextStore $attachmentTextStore
   *   Request-scoped attachment stext cache.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   Config factory.
   * @param \Drupal\Core\Database\Connection $database
   *   Database connection used to load content_format term IDs.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   Cache backend for content_format term IDs.
   */
  public function __construct(
    protected readonly ReportAttachmentTextStore $attachmentTextStore,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly Connection $database,
    protected readonly CacheBackendInterface $cache,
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
    if ($outcome === NULL) {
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
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity being classified.
   *
   * @return \Drupal\reliefweb_ai\Dto\ReportContentFormatDetectionResult|null
   *   Resolution outcome, or NULL when no heuristic applies.
   */
  public function resolveContentFormat(FieldableEntityInterface $entity): ?ReportContentFormatDetectionResult {
    // @todo add more heuristics for other formats.
    return $this->detectUnDocument($entity);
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
    $term_id = $this->getContentFormatTermId(self::TERM_ID_KEY_UN_DOCUMENT);
    if ($term_id === NULL) {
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
   * Resolve a configured content format term ID after DB verification.
   *
   * @param string $key
   *   Key under content_format_detection.term_ids (e.g. un_document).
   *
   * @return int|null
   *   Verified term ID, or NULL when missing from config or taxonomy.
   */
  protected function getContentFormatTermId(string $key): ?int {
    $verified = $this->getVerifiedContentFormatTermIds();
    return $verified[$key] ?? NULL;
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
      return $this->verifiedContentFormatTermIds = [];
    }

    $existing = $this->getContentFormatTermIdSet();
    $verified = [];
    foreach ($configured as $key => $tid) {
      if (!is_string($key) || $key === '') {
        continue;
      }
      if (!is_int($tid) && !(is_string($tid) && ctype_digit($tid))) {
        continue;
      }
      $tid = (int) $tid;
      if ($tid > 0 && isset($existing[$tid])) {
        $verified[$key] = $tid;
      }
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

}
