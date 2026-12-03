<?php

declare(strict_types=1);

namespace Drupal\Tests\reliefweb_ai\Unit;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\StatementInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\reliefweb_ai\Enum\ContentFormatDetectionSource;
use Drupal\reliefweb_ai\Service\ReportAttachmentTextStore;
use Drupal\reliefweb_ai\Service\ReportContentFormatDetector;
use Drupal\reliefweb_files\Plugin\Field\FieldType\ReliefWebFile;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests report content format heuristic detection.
 */
#[CoversClass(ReportContentFormatDetector::class)]
#[Group('reliefweb_ai')]
class ReportContentFormatDetectorTest extends UnitTestCase {

  /**
   * Title UN symbols produce a UN Document result without reading attachments.
   */
  public function testDetectUnDocumentFromTitle(): void {
    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->expects($this->never())->method('getSpans');

    $entity = $this->createMock(ContentEntityInterface::class);
    $entity->method('label')->willReturn('Paths to justice (A/HRC/60/CRP.7)');
    $entity->method('hasField')->willReturn(TRUE);

    $detector = $this->buildDetector($store);
    $outcome = $detector->resolveContentFormat($entity);

    $this->assertNotNull($outcome);
    $this->assertSame(11, $outcome->termId);
    $this->assertSame(ContentFormatDetectionSource::UnSymbol, $outcome->source);
    $this->assertSame('A/HRC/60/CRP.7', $outcome->matchedSymbol);
  }

  /**
   * Attachment header symbols produce a UN Document result.
   */
  public function testDetectUnDocumentFromAttachment(): void {
    $spans = [[
      'text' => 'A/HRC/60/22',
      'x' => 400.0,
      'y' => 40.0,
      'w' => 100.0,
      'h' => 12.0,
      'size' => 12.0,
    ]];

    $item = $this->createMock(ReliefWebFile::class);

    $file_field = new class($item) implements \IteratorAggregate {

      public function __construct(private ReliefWebFile $item) {}

      /**
       * {@inheritdoc}
       */
      public function isEmpty(): bool {
        return FALSE;
      }

      /**
       * {@inheritdoc}
       */
      public function getIterator(): \Traversable {
        yield $this->item;
      }

    };

    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->expects($this->once())
      ->method('getSpans')
      ->with($item, 1, 1)
      ->willReturn([$spans]);

    $entity = $this->createMock(ContentEntityInterface::class);
    $entity->method('label')->willReturn('Some report without a symbol in the title');
    $entity->method('hasField')->willReturnCallback(
      static fn(string $name): bool => in_array($name, ['field_file', 'field_content_format'], TRUE),
    );
    $entity->method('get')->willReturnCallback(
      static fn(string $name) => $name === 'field_file' ? $file_field : NULL,
    );

    $detector = $this->buildDetector($store);
    $outcome = $detector->detectUnDocument($entity);

    $this->assertNotNull($outcome);
    $this->assertSame(11, $outcome->termId);
    $this->assertSame('A/HRC/60/22', $outcome->matchedSymbol);
  }

  /**
   * Miss leaves content format unchanged.
   */
  public function testUpdateContentFormatMissLeavesField(): void {
    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->method('getSpans')->willReturn([]);

    $format_field = $this->contentFormatField(8);

    $file_field = new class() implements \IteratorAggregate {

      /**
       * {@inheritdoc}
       */
      public function isEmpty(): bool {
        return TRUE;
      }

      /**
       * {@inheritdoc}
       */
      public function getIterator(): \Traversable {
        return new \ArrayIterator([]);
      }

    };

    $entity = $this->createMock(ContentEntityInterface::class);
    $entity->method('label')->willReturn('News release with no UN symbol');
    $entity->method('hasField')->willReturn(TRUE);
    $entity->method('get')->willReturnCallback(static function (string $name) use ($format_field, $file_field) {
      return match ($name) {
        'field_content_format' => $format_field,
        'field_file' => $file_field,
        default => NULL,
      };
    });
    $entity->expects($this->never())->method('set');

    $detector = $this->buildDetector($store);
    $this->assertNull($detector->updateContentFormat($entity));
  }

  /**
   * Hit updates content format when the value differs.
   */
  public function testUpdateContentFormatHitSetsField(): void {
    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->expects($this->never())->method('getSpans');

    $format_field = $this->contentFormatField(8);

    $entity = $this->createMock(ContentEntityInterface::class);
    $entity->method('label')->willReturn('Report A/80/337 overview');
    $entity->method('hasField')->willReturn(TRUE);
    $entity->method('get')->willReturnCallback(static function (string $name) use ($format_field) {
      return $name === 'field_content_format' ? $format_field : NULL;
    });
    $entity->expects($this->once())
      ->method('set')
      ->with('field_content_format', 11)
      ->willReturnCallback(static function ($name, $value) use ($format_field, $entity) {
        $format_field->target_id = $value;
        return $entity;
      });

    $detector = $this->buildDetector($store);
    $this->assertSame(['field_content_format'], $detector->updateContentFormat($entity));
    $this->assertSame(11, $format_field->target_id);
  }

  /**
   * Hit with the same term ID does not rewrite the field.
   */
  public function testUpdateContentFormatNoopWhenAlreadyUnDocument(): void {
    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->expects($this->never())->method('getSpans');

    $format_field = $this->contentFormatField(11);

    $entity = $this->createMock(ContentEntityInterface::class);
    $entity->method('label')->willReturn('Already tagged A/HRC/60/22');
    $entity->method('hasField')->willReturn(TRUE);
    $entity->method('get')->willReturnCallback(static function (string $name) use ($format_field) {
      return $name === 'field_content_format' ? $format_field : NULL;
    });
    $entity->expects($this->never())->method('set');

    $detector = $this->buildDetector($store);
    $this->assertNull($detector->updateContentFormat($entity));
  }

  /**
   * Missing/invalid configured term ID skips UN Document detection.
   */
  public function testDetectUnDocumentSkipsWhenTermMissingFromDatabase(): void {
    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->expects($this->never())->method('getSpans');

    $entity = $this->createMock(ContentEntityInterface::class);
    $entity->method('label')->willReturn('Paths to justice (A/HRC/60/CRP.7)');
    $entity->method('hasField')->willReturn(TRUE);
    $entity->expects($this->never())->method('set');

    $detector = $this->buildDetector($store, un_document_term_id: 11, term_exists: FALSE);
    $this->assertNull($detector->resolveContentFormat($entity));
  }

  /**
   * Configured term ID from settings is used when verified in the database.
   */
  public function testDetectUnDocumentUsesConfiguredTermId(): void {
    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->expects($this->never())->method('getSpans');

    $entity = $this->createMock(ContentEntityInterface::class);
    $entity->method('label')->willReturn('Doc S/2025/706');
    $entity->method('hasField')->willReturn(TRUE);

    $detector = $this->buildDetector($store, un_document_term_id: 99);
    $outcome = $detector->resolveContentFormat($entity);

    $this->assertNotNull($outcome);
    $this->assertSame(99, $outcome->termId);
    $this->assertSame('S/2025/706', $outcome->matchedSymbol);
  }

  /**
   * Revision-log clause includes the matched symbol.
   */
  public function testRevisionLogIncludesSymbol(): void {
    $store = $this->createMock(ReportAttachmentTextStore::class);
    $entity = $this->createMock(ContentEntityInterface::class);
    $entity->method('label')->willReturn('Doc S/2025/706');
    $entity->method('hasField')->willReturn(FALSE);

    $detector = $this->buildDetector($store);
    $outcome = $detector->resolveContentFormat($entity);
    $this->assertNotNull($outcome);
    $this->assertSame(
      'Content format set to UN Document (symbol S/2025/706).',
      $outcome->formatRevisionLogMessage(),
    );
  }

  /**
   * Build a detector with mocked config, cache, and vocabulary term IDs.
   *
   * @param \Drupal\reliefweb_ai\Service\ReportAttachmentTextStore $store
   *   Attachment text store.
   * @param int $un_document_term_id
   *   Configured UN Document term ID.
   * @param bool $term_exists
   *   Whether that term ID is present in the content_format vocabulary set.
   *
   * @return \Drupal\reliefweb_ai\Service\ReportContentFormatDetector
   *   Detector under test.
   */
  private function buildDetector(
    ReportAttachmentTextStore $store,
    int $un_document_term_id = 11,
    bool $term_exists = TRUE,
  ): ReportContentFormatDetector {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->with('content_format_detection.term_ids')
      ->willReturn([
        ReportContentFormatDetector::TERM_ID_KEY_UN_DOCUMENT => $un_document_term_id,
      ]);

    $config_factory = $this->createMock(ConfigFactoryInterface::class);
    $config_factory->method('get')
      ->with('reliefweb_ai.settings')
      ->willReturn($config);

    $existing_tids = $term_exists ? [$un_document_term_id] : [];

    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchCol')->willReturn($existing_tids);

    $select = $this->createMock(SelectInterface::class);
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('execute')->willReturn($statement);

    $database = $this->createMock(Connection::class);
    $database->method('select')
      ->with('taxonomy_term_field_data', 't')
      ->willReturn($select);

    $cache = $this->createMock(CacheBackendInterface::class);
    $cache->method('get')->willReturn(FALSE);
    $cache->method('set');

    return new ReportContentFormatDetector($store, $config_factory, $database, $cache);
  }

  /**
   * Stub a content format field item exposing target_id.
   *
   * @param int $target_id
   *   Current content format term ID.
   *
   * @return object
   *   Field item stub with a public target_id property.
   */
  private function contentFormatField(int $target_id): object {
    return new class($target_id) {

      /**
       * Content format term ID.
       *
       * Named to mirror the Drupal field item API.
       */
      // phpcs:ignore Drupal.NamingConventions.ValidVariableName.LowerCamelName
      public mixed $target_id;

      /**
       * Constructs the content format field stub.
       *
       * @param int $target_id
       *   Content format term ID.
       */
      public function __construct(int $target_id) {
        $this->target_id = $target_id;
      }

    };
  }

}
