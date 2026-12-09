<?php

declare(strict_types=1);

namespace Drupal\reliefweb_ai\Service;

use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\reliefweb_files\Plugin\Field\FieldType\ReliefWebFile;

/**
 * Request-scoped cache of MuPDF structured text spans for report attachments.
 *
 * Keyed by file UUID and inclusive page range. Shared by content-format and
 * language detection during post-classification / simulation, then cleared.
 */
class ReportAttachmentTextStore {

  /**
   * Cached extracts keyed by file UUID.
   *
   * @var array<string, array{from: int, to: int, pages: list<list<array{text: string, x: float, y: float, w: float, h: float, size: float}>>}>
   */
  private array $cache = [];

  /**
   * Get structured text spans for a page range, using cache when possible.
   *
   * If a cached extract already covers the requested range, returns a slice.
   * If the cache covers fewer pages, re-extracts the wider range and replaces
   * the entry.
   *
   * @param \Drupal\reliefweb_files\Plugin\Field\FieldType\ReliefWebFile $item
   *   Attachment field item.
   * @param int $from
   *   First page (1-based, inclusive).
   * @param int $to
   *   Last page (1-based, inclusive).
   *
   * @return list<list<array{text: string, x: float, y: float, w: float, h: float, size: float}>>
   *   Per-page span lists for the requested range (may be empty).
   */
  public function getSpans(ReliefWebFile $item, int $from, int $to): array {
    $from = max(1, $from);
    $to = max($from, $to);
    $uuid = $this->resolveFileUuid($item);
    if ($uuid === '') {
      return $this->extract($item, $from, $to);
    }

    if (isset($this->cache[$uuid])) {
      $entry = $this->cache[$uuid];
      if ($entry['from'] <= $from && $entry['to'] >= $to) {
        return array_slice(
          $entry['pages'],
          $from - $entry['from'],
          $to - $from + 1,
        );
      }
    }

    // Extract the widest needed range so later callers can reuse it.
    $extract_from = $from;
    $extract_to = $to;
    if (isset($this->cache[$uuid])) {
      $extract_from = min($this->cache[$uuid]['from'], $from);
      $extract_to = max($this->cache[$uuid]['to'], $to);
    }

    $pages = $this->extract($item, $extract_from, $extract_to);
    $this->cache[$uuid] = [
      'from' => $extract_from,
      'to' => $extract_to,
      'pages' => $pages,
    ];

    return array_slice(
      $pages,
      $from - $extract_from,
      $to - $from + 1,
    );
  }

  /**
   * Drop cached extracts for an entity's attachment file UUIDs.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   Entity whose attachments should be cleared from the cache.
   */
  public function clearForEntity(FieldableEntityInterface $entity): void {
    foreach ($this->collectFileUuids($entity) as $uuid) {
      unset($this->cache[$uuid]);
    }
  }

  /**
   * Clear the entire cache (tests / end of request hygiene).
   */
  public function clearAll(): void {
    $this->cache = [];
  }

  /**
   * Whether a file UUID currently has a cache entry (tests).
   *
   * @param string $uuid
   *   File UUID.
   *
   * @return bool
   *   TRUE when cached.
   */
  public function has(string $uuid): bool {
    return isset($this->cache[$uuid]);
  }

  /**
   * Extract spans via the field item (overridable in tests).
   *
   * @param \Drupal\reliefweb_files\Plugin\Field\FieldType\ReliefWebFile $item
   *   Attachment field item.
   * @param int $from
   *   First page.
   * @param int $to
   *   Last page.
   *
   * @return list<list<array{text: string, x: float, y: float, w: float, h: float, size: float}>>
   *   Per-page spans.
   */
  protected function extract(ReliefWebFile $item, int $from, int $to): array {
    return $item->extractStructuredTextSpans($from, $to);
  }

  /**
   * Resolve a stable cache key for an attachment item.
   *
   * @param \Drupal\reliefweb_files\Plugin\Field\FieldType\ReliefWebFile $item
   *   Attachment field item.
   *
   * @return string
   *   File UUID, or empty string when unavailable.
   */
  protected function resolveFileUuid(ReliefWebFile $item): string {
    return (string) ($item->getFileUuid() ?: $item->getUuid() ?: '');
  }

  /**
   * Collect attachment file UUIDs from an entity.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   Entity with optional field_file.
   *
   * @return list<string>
   *   Non-empty file UUIDs.
   */
  protected function collectFileUuids(FieldableEntityInterface $entity): array {
    if (!$entity->hasField('field_file') || $entity->get('field_file')->isEmpty()) {
      return [];
    }

    $uuids = [];
    foreach ($entity->get('field_file') as $item) {
      if (!$item instanceof ReliefWebFile) {
        continue;
      }
      $uuid = $this->resolveFileUuid($item);
      if ($uuid !== '') {
        $uuids[] = $uuid;
      }
    }
    return $uuids;
  }

}
