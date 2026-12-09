<?php

declare(strict_types=1);

namespace Drupal\Tests\reliefweb_ai\Unit;

use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\reliefweb_ai\Service\ReportAttachmentTextStore;
use Drupal\reliefweb_files\Plugin\Field\FieldType\ReliefWebFile;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests request-scoped attachment stext caching.
 */
#[CoversClass(ReportAttachmentTextStore::class)]
#[Group('reliefweb_ai')]
class ReportAttachmentTextStoreTest extends UnitTestCase {

  /**
   * Second request for the same range uses the cached extract.
   */
  public function testGetSpansCachesSameRange(): void {
    $page = [
      [
        'text' => 'A/HRC/60/22',
        'x' => 1.0,
        'y' => 1.0,
        'w' => 10.0,
        'h' => 10.0,
        'size' => 10.0,
      ],
    ];

    $store = new class([$page]) extends ReportAttachmentTextStore {

      /**
       * Pages returned by extract.
       *
       * @var list<list<array{text: string, x: float, y: float, w: float, h: float, size: float}>>
       */
      private array $pages;

      /**
       * Extract call count.
       */
      public int $extractCalls = 0;

      /**
       * Constructs the test store.
       *
       * @param list<list<array{text: string, x: float, y: float, w: float, h: float, size: float}>> $pages
       *   Pages returned by extract.
       */
      public function __construct(array $pages) {
        $this->pages = $pages;
      }

      /**
       * {@inheritdoc}
       */
      protected function extract(ReliefWebFile $item, int $from, int $to): array {
        $this->extractCalls++;
        return array_slice($this->pages, $from - 1, $to - $from + 1);
      }

      /**
       * {@inheritdoc}
       */
      protected function resolveFileUuid(ReliefWebFile $item): string {
        return 'file-uuid-1';
      }

    };

    $item = $this->createMock(ReliefWebFile::class);
    $first = $store->getSpans($item, 1, 1);
    $second = $store->getSpans($item, 1, 1);

    $this->assertSame($page, $first[0]);
    $this->assertSame($first, $second);
    $this->assertSame(1, $store->extractCalls);
    $this->assertTrue($store->has('file-uuid-1'));
  }

  /**
   * Asking for a wider range upgrades the cache with another extract.
   */
  public function testGetSpansUpgradesRange(): void {
    $pages = [
      [['text' => 'p1', 'x' => 0.0, 'y' => 0.0, 'w' => 1.0, 'h' => 1.0, 'size' => 1.0]],
      [['text' => 'p2', 'x' => 0.0, 'y' => 0.0, 'w' => 1.0, 'h' => 1.0, 'size' => 1.0]],
      [['text' => 'p3', 'x' => 0.0, 'y' => 0.0, 'w' => 1.0, 'h' => 1.0, 'size' => 1.0]],
    ];

    $store = new class($pages) extends ReportAttachmentTextStore {

      /**
       * Full page set.
       *
       * @var list<list<array{text: string, x: float, y: float, w: float, h: float, size: float}>>
       */
      private array $pages;

      /**
       * Extract call count.
       */
      public int $extractCalls = 0;

      /**
       * Last extracted range.
       *
       * @var array{0: int, 1: int}|null
       */
      public ?array $lastRange = NULL;

      public function __construct(array $pages) {
        $this->pages = $pages;
      }

      /**
       * {@inheritdoc}
       */
      protected function extract(ReliefWebFile $item, int $from, int $to): array {
        $this->extractCalls++;
        $this->lastRange = [$from, $to];
        return array_slice($this->pages, $from - 1, $to - $from + 1);
      }

      /**
       * {@inheritdoc}
       */
      protected function resolveFileUuid(ReliefWebFile $item): string {
        return 'file-uuid-2';
      }

    };

    $item = $this->createMock(ReliefWebFile::class);
    $one = $store->getSpans($item, 1, 1);
    $this->assertCount(1, $one);
    $this->assertSame([1, 1], $store->lastRange);

    $three = $store->getSpans($item, 1, 3);
    $this->assertCount(3, $three);
    $this->assertSame([1, 3], $store->lastRange);
    $this->assertSame(2, $store->extractCalls);

    $again = $store->getSpans($item, 1, 2);
    $this->assertCount(2, $again);
    $this->assertSame(2, $store->extractCalls);
  }

  /**
   * ClearForEntity drops cached UUIDs for the entity's attachments.
   */
  public function testClearForEntity(): void {
    $store = new class() extends ReportAttachmentTextStore {

      /**
       * {@inheritdoc}
       */
      protected function extract(ReliefWebFile $item, int $from, int $to): array {
        return [[['text' => 'x', 'x' => 0.0, 'y' => 0.0, 'w' => 1.0, 'h' => 1.0, 'size' => 1.0]]];
      }

      /**
       * {@inheritdoc}
       */
      protected function resolveFileUuid(ReliefWebFile $item): string {
        return 'clear-me';
      }

      /**
       * {@inheritdoc}
       */
      protected function collectFileUuids(FieldableEntityInterface $entity): array {
        return ['clear-me'];
      }

    };

    $item = $this->createMock(ReliefWebFile::class);
    $store->getSpans($item, 1, 1);
    $this->assertTrue($store->has('clear-me'));

    $entity = $this->createMock(FieldableEntityInterface::class);
    $store->clearForEntity($entity);
    $this->assertFalse($store->has('clear-me'));
  }

}
