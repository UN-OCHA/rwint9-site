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
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\reliefweb_ai\Dto\SourceFormatHistoryResult;
use Drupal\reliefweb_ai\Enum\ContentFormatDetectionSource;
use Drupal\reliefweb_ai\Enum\ContentFormatTermKey;
use Drupal\reliefweb_ai\Service\ReportAttachmentTextStore;
use Drupal\reliefweb_ai\Service\ReportContentFormatDetector;
use Drupal\reliefweb_ai\Service\ReportSourceFormatHistory;
use Drupal\reliefweb_files\Plugin\Field\FieldType\ReliefWebFile;
use Drupal\reliefweb_ocha_ai_helper\Dto\ContentFormatClassifyResponse;
use Drupal\reliefweb_ocha_ai_helper\Service\OchaAiHelperClient;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\ClientInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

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
   * UN symbol beats a matching title keyword.
   */
  public function testUnSymbolBeatsTitleKeyword(): void {
    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->expects($this->never())->method('getSpans');

    $entity = $this->createMock(ContentEntityInterface::class);
    $entity->method('label')->willReturn('S/2025/1 Situation Report');
    $entity->method('hasField')->willReturn(TRUE);
    $entity->method('get')->willReturn($this->emptyFileField());

    $detector = $this->buildDetector($store);
    $outcome = $detector->resolveContentFormat($entity);

    $this->assertSame(ContentFormatDetectionSource::UnSymbol, $outcome->source);
    $this->assertSame(11, $outcome->termId);
    $this->assertSame('S/2025/1', $outcome->matchedSymbol);
  }

  /**
   * Attachment header symbols produce a UN Document result.
   */
  public function testDetectUnDocumentFromAttachment(): void {
    $spans = [
      [
        'text' => 'A/HRC/60/22',
        'x' => 400.0,
        'y' => 40.0,
        'w' => 100.0,
        'h' => 12.0,
        'size' => 12.0,
      ],
    ];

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
   * No-file keyword match sets Situation Report.
   */
  public function testNoFileTitleKeywordSituationReport(): void {
    $store = $this->createMock(ReportAttachmentTextStore::class);
    $entity = $this->entityWithFields(
      'Yemen Situation Report No. 4',
      file_field: $this->emptyFileField(),
    );

    $detector = $this->buildDetector($store);
    $outcome = $detector->resolveContentFormat($entity);

    $this->assertSame(ContentFormatDetectionSource::TitleKeyword, $outcome->source);
    $this->assertSame(10, $outcome->termId);
    $this->assertSame('situation report', $outcome->detail);
  }

  /**
   * No-file keyword match sets Analysis for key messages.
   */
  public function testNoFileTitleKeywordAnalysis(): void {
    $store = $this->createMock(ReportAttachmentTextStore::class);
    $entity = $this->entityWithFields(
      'Cluster Key Messages — March',
      file_field: $this->emptyFileField(),
    );

    $detector = $this->buildDetector($store);
    $outcome = $detector->resolveContentFormat($entity);

    $this->assertSame(ContentFormatDetectionSource::TitleKeyword, $outcome->source);
    $this->assertSame(3, $outcome->termId);
    $this->assertSame('key messages', $outcome->detail);
  }

  /**
   * No-file keyword match sets Other for meeting minutes.
   */
  public function testNoFileTitleKeywordOther(): void {
    $store = $this->createMock(ReportAttachmentTextStore::class);
    $entity = $this->entityWithFields(
      'HCT Meeting Minutes 12 Jan',
      file_field: $this->emptyFileField(),
    );

    $detector = $this->buildDetector($store);
    $outcome = $detector->resolveContentFormat($entity);

    $this->assertSame(ContentFormatDetectionSource::TitleKeyword, $outcome->source);
    $this->assertSame(9, $outcome->termId);
    $this->assertSame('meeting minutes', $outcome->detail);
  }

  /**
   * No-file without keyword defaults to News and Press Release.
   */
  public function testNoFileDefaultNews(): void {
    $store = $this->createMock(ReportAttachmentTextStore::class);
    $entity = $this->entityWithFields(
      'Agency press briefing on access',
      file_field: $this->emptyFileField(),
    );

    $detector = $this->buildDetector($store);
    $outcome = $detector->resolveContentFormat($entity);

    $this->assertSame(ContentFormatDetectionSource::NoFileDefault, $outcome->source);
    $this->assertSame(8, $outcome->termId);
    $note = $outcome->formatSimulationNote();
    $this->assertSame('(source: @label)', $note->getUntranslatedString());
    $this->assertSame('No File Default', $note->getArguments()['@label']);
    $this->assertSame(
      'Content format set to News and Press Release (source: No File Default).',
      $outcome->formatRevisionLogMessage(),
    );
  }

  /**
   * With-file keyword skips title-image classify.
   */
  public function testWithFileTitleKeywordSkipsTitleImage(): void {
    $item = $this->createMock(ReliefWebFile::class);
    $item->expects($this->never())->method('canHaveGeneratedPreview');

    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->method('getSpans')->willReturn([]);

    $entity = $this->entityWithFields(
      'Syria Situation Report No. 12',
      file_field: $this->fileField([$item]),
    );

    $detector = $this->buildTitleImageStubDetector(
      $store,
      classify_result: ['label' => 'Map', 'prob' => 0.99],
      preview_path: '/tmp/preview-large.png',
    );
    $outcome = $detector->resolveContentFormat($entity);

    $this->assertSame(ContentFormatDetectionSource::TitleKeyword, $outcome->source);
    $this->assertSame(10, $outcome->termId);
  }

  /**
   * With-file no keyword reaches title-image classify.
   */
  public function testWithFileNoKeywordCallsTitleImage(): void {
    $item = $this->createMock(ReliefWebFile::class);
    $item->method('canHaveGeneratedPreview')->willReturn(TRUE);
    $item->method('hasPageCount')->willReturn(TRUE);
    $item->method('getPageCount')->willReturn(1);

    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->method('getSpans')->willReturn([]);

    $entity = $this->entityWithFields(
      'Flood extent map',
      file_field: $this->fileField([$item]),
    );

    $detector = $this->buildTitleImageStubDetector(
      $store,
      classify_result: ['label' => 'Map', 'prob' => 0.95],
      preview_path: '/tmp/preview-large.png',
    );
    $outcome = $detector->resolveContentFormat($entity);

    $this->assertSame(ContentFormatDetectionSource::TitleImage, $outcome->source);
    $this->assertSame(12, $outcome->termId);
  }

  /**
   * Helper outage preserves the classifier (no Other default).
   */
  public function testHelperOutagePreservesClassifier(): void {
    $item = $this->createMock(ReliefWebFile::class);
    $item->method('canHaveGeneratedPreview')->willReturn(TRUE);

    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->method('getSpans')->willReturn([]);

    $entity = $this->entityWithFields(
      'Attachment needing classify',
      file_field: $this->fileField([$item]),
      source_field: $this->sourceField(42),
    );

    $history = $this->createMock(ReportSourceFormatHistory::class);
    $history->expects($this->never())->method('getDominantFormat');

    $detector = $this->buildTitleImageStubDetector(
      $store,
      classify_result: NULL,
      preview_path: '/tmp/preview-large.png',
      helper_available: FALSE,
      source_history: $history,
    );
    $outcome = $detector->resolveContentFormat($entity);

    $this->assertFalse($outcome->shouldApply());
    $this->assertSame(ContentFormatDetectionSource::None, $outcome->source);
    $this->assertSame('helper outage', $outcome->detail);
  }

  /**
   * Classify request exception preserves the classifier.
   */
  public function testHelperRequestExceptionPreservesClassifier(): void {
    $item = $this->createMock(ReliefWebFile::class);
    $item->method('canHaveGeneratedPreview')->willReturn(TRUE);
    $item->method('hasPageCount')->willReturn(TRUE);
    $item->method('getPageCount')->willReturn(1);

    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->method('getSpans')->willReturn([]);

    $entity = $this->entityWithFields(
      'Attachment with helper error',
      file_field: $this->fileField([$item]),
    );

    $history = $this->createMock(ReportSourceFormatHistory::class);
    $history->expects($this->never())->method('getDominantFormat');

    $detector = $this->buildTitleImageStubDetector(
      $store,
      classify_result: NULL,
      preview_path: '/tmp/preview-large.png',
      throw_classify_exception: TRUE,
      source_history: $history,
    );
    $outcome = $detector->resolveContentFormat($entity);

    $this->assertFalse($outcome->shouldApply());
    $this->assertSame(ContentFormatDetectionSource::None, $outcome->source);
    $this->assertSame('helper outage', $outcome->detail);
  }

  /**
   * Title-image soft miss falls through to source history.
   */
  public function testTitleImageSoftMissUsesSourceHistory(): void {
    $item = $this->createMock(ReliefWebFile::class);
    $item->method('canHaveGeneratedPreview')->willReturn(TRUE);

    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->method('getSpans')->willReturn([]);

    $entity = $this->entityWithFields(
      'Attachment without preview',
      file_field: $this->fileField([$item]),
      source_field: $this->sourceField(42),
    );

    $history = $this->createMock(ReportSourceFormatHistory::class);
    $history->expects($this->once())
      ->method('getDominantFormat')
      ->with(42, $this->anything())
      ->willReturn(new SourceFormatHistoryResult(
        ContentFormatTermKey::Assessment,
        0.8,
        10,
      ));

    $detector = $this->buildTitleImageStubDetector(
      $store,
      classify_result: ['label' => 'Map', 'prob' => 0.99],
      preview_path: NULL,
      source_history: $history,
    );
    $outcome = $detector->resolveContentFormat($entity);

    $this->assertSame(ContentFormatDetectionSource::SourceHistory, $outcome->source);
    $this->assertSame(5, $outcome->termId);
    $this->assertSame('assessment 80% n=10', $outcome->detail);
  }

  /**
   * Title-image soft miss without history defaults to Other.
   */
  public function testTitleImageSoftMissDefaultsToOther(): void {
    $item = $this->createMock(ReliefWebFile::class);
    $item->method('canHaveGeneratedPreview')->willReturn(TRUE);

    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->method('getSpans')->willReturn([]);

    $entity = $this->entityWithFields(
      'Attachment without preview',
      file_field: $this->fileField([$item]),
    );

    $detector = $this->buildTitleImageStubDetector(
      $store,
      classify_result: ['label' => 'Map', 'prob' => 0.99],
      preview_path: NULL,
    );
    $outcome = $detector->resolveContentFormat($entity);

    $this->assertSame(ContentFormatDetectionSource::OtherDefault, $outcome->source);
    $this->assertSame(9, $outcome->termId);
    $this->assertSame(
      'Content format set to Other (source: Other Default).',
      $outcome->formatRevisionLogMessage(),
    );
  }

  /**
   * Miss leaves content format unchanged when already News (no-file default).
   */
  public function testUpdateContentFormatMissLeavesField(): void {
    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->method('getSpans')->willReturn([]);

    $format_field = $this->contentFormatField(8);
    $file_field = $this->emptyFileField();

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
   * Missing UN Document term falls through to no-file News default.
   */
  public function testDetectUnDocumentSkipsWhenTermMissingFromDatabase(): void {
    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->expects($this->never())->method('getSpans');

    $entity = $this->createMock(ContentEntityInterface::class);
    $entity->method('label')->willReturn('Paths to justice (A/HRC/60/CRP.7)');
    $entity->method('hasField')->willReturn(FALSE);
    $entity->expects($this->never())->method('set');

    $detector = $this->buildDetector($store, un_document_term_id: 11, term_exists: FALSE);
    $outcome = $detector->resolveContentFormat($entity);
    $this->assertTrue($outcome->shouldApply());
    $this->assertSame(ContentFormatDetectionSource::NoFileDefault, $outcome->source);
    $this->assertSame(8, $outcome->termId);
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

    $detector = $this->buildDetector($store, un_document_term_id: 99, existing_tids: [99, 12, 12570, 8, 10, 3, 9, 5]);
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
    $note = $outcome->formatSimulationNote();
    $this->assertSame('(source: @label — @detail)', $note->getUntranslatedString());
    $this->assertSame('UN Symbol', $note->getArguments()['@label']);
    $this->assertSame('S/2025/706', $note->getArguments()['@detail']);
    $this->assertSame(
      'Content format set to UN Document (source: UN Symbol — S/2025/706).',
      $outcome->formatRevisionLogMessage(),
    );
  }

  /**
   * UN symbol short-circuits title-image classify.
   */
  public function testUnDocumentShortCircuitsTitleImage(): void {
    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->expects($this->never())->method('getSpans');

    $entity = $this->createMock(ContentEntityInterface::class);
    $entity->method('label')->willReturn('Paths to justice (A/HRC/60/CRP.7)');
    $entity->method('hasField')->willReturn(TRUE);

    $detector = $this->buildTitleImageStubDetector(
      $store,
      classify_result: ['label' => 'Map', 'prob' => 0.99],
    );
    $outcome = $detector->resolveContentFormat($entity);

    $this->assertNotNull($outcome);
    $this->assertSame(ContentFormatDetectionSource::UnSymbol, $outcome->source);
    $this->assertSame(11, $outcome->termId);
  }

  /**
   * Title-image Map label sets Map term ID.
   */
  public function testDetectTitleImageFormatMap(): void {
    $item = $this->createMock(ReliefWebFile::class);
    $item->method('canHaveGeneratedPreview')->willReturn(TRUE);
    $item->method('hasPageCount')->willReturn(TRUE);
    $item->method('getPageCount')->willReturn(1);

    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->method('getSpans')->willReturn([]);

    $entity = $this->entityWithFields(
      'Flood extent map',
      file_field: $this->fileField([$item]),
    );

    $detector = $this->buildTitleImageStubDetector(
      $store,
      classify_result: ['label' => 'Map', 'prob' => 0.95],
      preview_path: '/tmp/preview-large.png',
    );
    $outcome = $detector->resolveContentFormat($entity);

    $this->assertNotNull($outcome);
    $this->assertSame(ContentFormatDetectionSource::TitleImage, $outcome->source);
    $this->assertSame(12, $outcome->termId);
    $this->assertSame('Map', $outcome->detail);
    $note = $outcome->formatSimulationNote();
    $this->assertSame('(source: @label)', $note->getUntranslatedString());
    $this->assertSame('Title + Preview', $note->getArguments()['@label']);
    $this->assertSame(
      'Content format set to Map (source: Title + Preview).',
      $outcome->formatRevisionLogMessage(),
    );
  }

  /**
   * Title-image Infographic label sets Infographic term ID.
   */
  public function testDetectTitleImageFormatInfographic(): void {
    $item = $this->createMock(ReliefWebFile::class);
    $item->method('canHaveGeneratedPreview')->willReturn(TRUE);
    $item->method('hasPageCount')->willReturn(TRUE);
    $item->method('getPageCount')->willReturn(1);

    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->method('getSpans')->willReturn([]);

    $entity = $this->entityWithFields(
      'Key figures dashboard',
      file_field: $this->fileField([$item]),
    );

    $detector = $this->buildTitleImageStubDetector(
      $store,
      classify_result: ['label' => 'Infographic', 'prob' => 0.91],
      preview_path: '/tmp/preview-large.png',
    );
    $outcome = $detector->detectTitleImageFormat($entity);

    $this->assertNotNull($outcome);
    $this->assertSame(12570, $outcome->termId);
    $this->assertSame('Infographic', $outcome->detail);
  }

  /**
   * Title-image Other applies the Other content format term.
   */
  public function testDetectTitleImageFormatOther(): void {
    $item = $this->createMock(ReliefWebFile::class);
    $item->method('canHaveGeneratedPreview')->willReturn(TRUE);
    $item->method('hasPageCount')->willReturn(TRUE);
    $item->method('getPageCount')->willReturn(4);

    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->method('getSpans')->willReturn([]);

    $entity = $this->entityWithFields(
      'Miscellaneous briefing note',
      file_field: $this->fileField([$item]),
    );

    $detector = $this->buildTitleImageStubDetector(
      $store,
      classify_result: ['label' => 'Other', 'prob' => 0.99],
      preview_path: '/tmp/preview-large.png',
    );
    $outcome = $detector->resolveContentFormat($entity);

    $this->assertNotNull($outcome);
    $this->assertSame(ContentFormatDetectionSource::TitleImage, $outcome->source);
    $this->assertSame(9, $outcome->termId);
    $this->assertSame('Other', $outcome->detail);
  }

  /**
   * Title-image Situation Report applies the matching term.
   */
  public function testDetectTitleImageFormatSituationReport(): void {
    $item = $this->createMock(ReliefWebFile::class);
    $item->method('canHaveGeneratedPreview')->willReturn(TRUE);
    $item->method('hasPageCount')->willReturn(TRUE);
    $item->method('getPageCount')->willReturn(8);

    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->method('getSpans')->willReturn([]);

    $entity = $this->entityWithFields(
      'Syria: Situation Report No. 12',
      file_field: $this->fileField([$item]),
    );

    $detector = $this->buildTitleImageStubDetector(
      $store,
      classify_result: ['label' => 'Situation Report', 'prob' => 0.88],
      preview_path: '/tmp/preview-large.png',
    );
    $outcome = $detector->detectTitleImageFormat($entity);

    $this->assertNotNull($outcome);
    $this->assertSame(10, $outcome->termId);
    $this->assertSame('Situation Report', $outcome->detail);
  }

  /**
   * Unknown classifier label falls through to Other default.
   */
  public function testDetectTitleImageFormatUnknownLabelFallsThrough(): void {
    $item = $this->createMock(ReliefWebFile::class);
    $item->method('canHaveGeneratedPreview')->willReturn(TRUE);
    $item->method('hasPageCount')->willReturn(TRUE);
    $item->method('getPageCount')->willReturn(1);

    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->method('getSpans')->willReturn([]);

    $entity = $this->entityWithFields(
      'Odd label from helper',
      file_field: $this->fileField([$item]),
    );

    $detector = $this->buildTitleImageStubDetector(
      $store,
      classify_result: ['label' => 'Not A Real Format', 'prob' => 0.99],
      preview_path: '/tmp/preview-large.png',
    );
    $outcome = $detector->resolveContentFormat($entity);
    $this->assertTrue($outcome->shouldApply());
    $this->assertSame(ContentFormatDetectionSource::OtherDefault, $outcome->source);
    $this->assertSame(9, $outcome->termId);
  }

  /**
   * Low top probability still applies (relative share, not abstain confidence).
   */
  public function testDetectTitleImageFormatAppliesLowProbabilityArgmax(): void {
    $item = $this->createMock(ReliefWebFile::class);
    $item->method('canHaveGeneratedPreview')->willReturn(TRUE);
    $item->method('hasPageCount')->willReturn(TRUE);
    $item->method('getPageCount')->willReturn(1);

    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->method('getSpans')->willReturn([]);

    $entity = $this->entityWithFields(
      'Maybe a map',
      file_field: $this->fileField([$item]),
    );

    $detector = $this->buildTitleImageStubDetector(
      $store,
      classify_result: ['label' => 'Map', 'prob' => 0.47],
      preview_path: '/tmp/preview-large.png',
    );
    $outcome = $detector->detectTitleImageFormat($entity);
    $this->assertNotNull($outcome);
    $this->assertTrue($outcome->shouldApply());
    $this->assertSame(12, $outcome->termId);
    $this->assertSame('Map', $outcome->detail);
  }

  /**
   * Failed preview falls through to Other when history has no dominant format.
   */
  public function testDetectTitleImageFormatMissingPreviewFallsThrough(): void {
    $item = $this->createMock(ReliefWebFile::class);
    $item->method('canHaveGeneratedPreview')->willReturn(TRUE);

    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->method('getSpans')->willReturn([]);

    $entity = $this->entityWithFields(
      'Attachment without preview',
      file_field: $this->fileField([$item]),
    );

    $detector = $this->buildTitleImageStubDetector(
      $store,
      classify_result: ['label' => 'Map', 'prob' => 0.99],
      preview_path: NULL,
    );
    $outcome = $detector->resolveContentFormat($entity);
    $this->assertTrue($outcome->shouldApply());
    $this->assertSame(ContentFormatDetectionSource::OtherDefault, $outcome->source);
    $this->assertSame(9, $outcome->termId);
  }

  /**
   * Build a detector with mocked config, cache, and vocabulary term IDs.
   *
   * @param \Drupal\reliefweb_ai\Service\ReportAttachmentTextStore $store
   *   Attachment text store.
   * @param int $un_document_term_id
   *   Configured UN Document term ID.
   * @param bool $term_exists
   *   Whether UN Document tid is present (legacy flag).
   * @param list<int>|null $existing_tids
   *   Explicit existing content_format tids, or NULL to derive from flags.
   *
   * @return \Drupal\reliefweb_ai\Service\ReportContentFormatDetector
   *   Detector under test.
   */
  private function buildDetector(
    ReportAttachmentTextStore $store,
    int $un_document_term_id = 11,
    bool $term_exists = TRUE,
    ?array $existing_tids = NULL,
  ): ReportContentFormatDetector {
    return $this->buildTitleImageStubDetector(
      $store,
      un_document_term_id: $un_document_term_id,
      term_exists: $term_exists,
      existing_tids: $existing_tids,
      classify_result: NULL,
      preview_path: NULL,
    );
  }

  /**
   * Build a detector with stubbed title-image preview/classify seams.
   *
   * @param \Drupal\reliefweb_ai\Service\ReportAttachmentTextStore $store
   *   Attachment text store.
   * @param array{label: string, prob?: float}|null $classify_result
   *   Stub classify label/prob, or NULL to simulate HTTP failure.
   * @param string|null $preview_path
   *   Stub large preview path, or NULL when preview cannot be built.
   * @param int $un_document_term_id
   *   Configured UN Document term ID.
   * @param bool $term_exists
   *   Whether to include the UN Document tid in the existing set.
   * @param list<int>|null $existing_tids
   *   Explicit existing tids.
   * @param bool $helper_available
   *   Whether to inject an ocha_ai_helper client.
   * @param bool $throw_classify_exception
   *   Whether callTitleImageClassify should throw a request exception.
   * @param \Drupal\reliefweb_ai\Service\ReportSourceFormatHistory|null $source_history
   *   Optional history mock; defaults to no dominant format.
   *
   * @return \Drupal\reliefweb_ai\Service\ReportContentFormatDetector
   *   Detector under test.
   */
  private function buildTitleImageStubDetector(
    ReportAttachmentTextStore $store,
    ?array $classify_result = NULL,
    ?string $preview_path = '/tmp/preview-large.png',
    int $un_document_term_id = 11,
    bool $term_exists = TRUE,
    ?array $existing_tids = NULL,
    bool $helper_available = TRUE,
    bool $throw_classify_exception = FALSE,
    ?ReportSourceFormatHistory $source_history = NULL,
  ): ReportContentFormatDetector {
    $term_ids = [
      ContentFormatTermKey::NewsAndPressRelease->value => 8,
      ContentFormatTermKey::SituationReport->value => 10,
      ContentFormatTermKey::Map->value => 12,
      ContentFormatTermKey::Infographic->value => 12570,
      ContentFormatTermKey::Analysis->value => 3,
      ContentFormatTermKey::Other->value => 9,
      ContentFormatTermKey::Assessment->value => 5,
      ContentFormatTermKey::ManualAndGuideline->value => 7,
      ContentFormatTermKey::Appeal->value => 4,
      ContentFormatTermKey::UnDocument->value => $un_document_term_id,
      ContentFormatTermKey::EvaluationAndLessonsLearned->value => 6,
    ];

    $title_keywords = [
      'no_file' => [
        ['pattern' => 'situation reports', 'format' => 'situation_report'],
        ['pattern' => 'situation report', 'format' => 'situation_report'],
        ['pattern' => 'key messages', 'format' => 'analysis'],
        ['pattern' => 'key message', 'format' => 'analysis'],
        ['pattern' => 'meeting minutes', 'format' => 'other'],
        ['pattern' => 'minutes of the meeting', 'format' => 'other'],
      ],
      'with_file' => [
        ['pattern' => 'situation reports', 'format' => 'situation_report'],
        ['pattern' => 'situation report', 'format' => 'situation_report'],
        ['pattern' => 'messages clés', 'format' => 'analysis'],
        ['pattern' => 'message clé', 'format' => 'analysis'],
        ['pattern' => 'meeting minutes', 'format' => 'other'],
        ['pattern' => 'minutes of the meeting', 'format' => 'other'],
        ['pattern' => 'comptes rendus', 'format' => 'other'],
        ['pattern' => 'compte rendu', 'format' => 'other'],
      ],
    ];

    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(static function (string $key) use ($term_ids, $title_keywords) {
      return match ($key) {
        'content_format_detection.term_ids' => $term_ids,
        'content_format_detection.title_image_classify' => [
          'timeout' => 30,
          'image_style' => 'large',
        ],
        'content_format_detection.title_keywords.no_file' => $title_keywords['no_file'],
        'content_format_detection.title_keywords.with_file' => $title_keywords['with_file'],
        'content_format_detection.source_history' => [
          'lookback_years' => 3,
          'min_sample' => 10,
          'min_share' => 0.7,
          'sample' => 'with_file',
        ],
        default => NULL,
      };
    });

    $helper_config = $this->createMock(ImmutableConfig::class);
    $helper_config->method('get')->willReturnCallback(static function (string $key) {
      return match ($key) {
        'base_url' => 'http://ocha-ai-helper',
        'timeout' => 30,
        default => NULL,
      };
    });

    $config_factory = $this->createMock(ConfigFactoryInterface::class);
    $config_factory->method('get')
      ->willReturnCallback(static function (string $name) use ($config, $helper_config) {
        return match ($name) {
          'reliefweb_ai.settings' => $config,
          'reliefweb_ocha_ai_helper.settings' => $helper_config,
          default => $config,
        };
      });

    if ($existing_tids === NULL) {
      $existing_tids = array_values($term_ids);
      if (!$term_exists) {
        $existing_tids = array_values(array_filter(
          $existing_tids,
          static fn(int $tid): bool => $tid !== $un_document_term_id,
        ));
      }
    }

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

    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $file_system = $this->createMock(FileSystemInterface::class);
    $ocha_ai_helper = NULL;
    if ($helper_available) {
      $ocha_ai_helper = new OchaAiHelperClient(
        $config_factory,
        $this->createMock(ClientInterface::class),
      );
    }
    $logger = $this->createMock(LoggerInterface::class);

    if ($source_history === NULL) {
      $source_history = $this->createMock(ReportSourceFormatHistory::class);
      $source_history->method('getDominantFormat')->willReturn(NULL);
    }

    $stub_response = NULL;
    if ($classify_result !== NULL) {
      $label = $classify_result['label'];
      $prob = (float) ($classify_result['prob'] ?? 0.0);
      $stub_response = new ContentFormatClassifyResponse(
        label: $label,
        probabilities: [$label => $prob],
      );
    }

    return new class(
      $store,
      $config_factory,
      $database,
      $cache,
      $entity_type_manager,
      $file_system,
      $source_history,
      $logger,
      $ocha_ai_helper,
      $preview_path,
      $stub_response,
      $throw_classify_exception,
    ) extends ReportContentFormatDetector {

      /**
       * Constructs the stub detector.
       */
      public function __construct(
        ReportAttachmentTextStore $attachmentTextStore,
        ConfigFactoryInterface $configFactory,
        Connection $database,
        CacheBackendInterface $cache,
        EntityTypeManagerInterface $entityTypeManager,
        FileSystemInterface $fileSystem,
        ReportSourceFormatHistory $sourceFormatHistory,
        LoggerInterface $logger,
        ?OchaAiHelperClient $ochaAiHelper,
        private readonly ?string $stubPreviewPath,
        private readonly ?ContentFormatClassifyResponse $stubClassifyResult,
        private readonly bool $throwClassifyException,
      ) {
        parent::__construct(
          $attachmentTextStore,
          $configFactory,
          $database,
          $cache,
          $entityTypeManager,
          $fileSystem,
          $sourceFormatHistory,
          $logger,
          $ochaAiHelper,
        );
      }

      /**
       * {@inheritdoc}
       */
      protected function ensureLargePreviewPath(ReliefWebFile $item, string $image_style_id): ?string {
        return $this->stubPreviewPath;
      }

      /**
       * {@inheritdoc}
       */
      protected function callTitleImageClassify(
        string $title,
        ?int $pagecount,
        string $image_path,
        float $timeout,
      ): ?ContentFormatClassifyResponse {
        if ($this->throwClassifyException) {
          $this->markHelperOutage('helper outage');
          return NULL;
        }
        return $this->stubClassifyResult;
      }

    };
  }

  /**
   * Build a content entity mock with optional file/source fields.
   *
   * @param string $title
   *   Entity label.
   * @param object|null $file_field
   *   Field list stub for field_file.
   * @param object|null $source_field
   *   Field list stub for field_source.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface
   *   Entity mock.
   */
  private function entityWithFields(
    string $title,
    ?object $file_field = NULL,
    ?object $source_field = NULL,
  ): ContentEntityInterface {
    $entity = $this->createMock(ContentEntityInterface::class);
    $entity->method('label')->willReturn($title);
    $entity->method('hasField')->willReturnCallback(
      static function (string $name) use ($file_field, $source_field): bool {
        return match ($name) {
          'field_file' => $file_field !== NULL,
          'field_source' => $source_field !== NULL,
          'field_content_format' => TRUE,
          default => FALSE,
        };
      },
    );
    $entity->method('get')->willReturnCallback(
      static function (string $name) use ($file_field, $source_field) {
        return match ($name) {
          'field_file' => $file_field,
          'field_source' => $source_field,
          default => NULL,
        };
      },
    );
    return $entity;
  }

  /**
   * Build an empty file field stub.
   *
   * @return object
   *   Empty field list.
   */
  private function emptyFileField(): object {
    return $this->fileField([]);
  }

  /**
   * Build a non-empty file field iterator of ReliefWebFile items.
   *
   * @param list<\Drupal\reliefweb_files\Plugin\Field\FieldType\ReliefWebFile> $items
   *   Field items.
   *
   * @return object
   *   Field list stub.
   */
  private function fileField(array $items): object {
    return new class($items) implements \IteratorAggregate {

      /**
       * Constructs the file field stub.
       *
       * @param list<\Drupal\reliefweb_files\Plugin\Field\FieldType\ReliefWebFile> $items
       *   Field items.
       */
      public function __construct(private array $items) {}

      /**
       * {@inheritdoc}
       */
      public function isEmpty(): bool {
        return $this->items === [];
      }

      /**
       * {@inheritdoc}
       */
      public function getIterator(): \Traversable {
        return new \ArrayIterator($this->items);
      }

    };
  }

  /**
   * Build a source field stub with a single target_id.
   *
   * @param int $tid
   *   Source taxonomy term ID.
   *
   * @return object
   *   Field list stub.
   */
  private function sourceField(int $tid): object {
    return new class($tid) {

      /**
       * Constructs the source field stub.
       *
       * @param int $tid
       *   Source taxonomy term ID.
       */
      public function __construct(private int $tid) {}

      /**
       * Whether the field is empty.
       */
      public function isEmpty(): bool {
        return FALSE;
      }

      /**
       * First field item.
       */
      public function first(): object {
        $tid = $this->tid;
        return new class($tid) {

          /**
           * Source term ID.
           */
          // phpcs:ignore Drupal.NamingConventions.ValidVariableName.LowerCamelName
          public mixed $target_id;

          /**
           * Constructs the item stub.
           */
          public function __construct(int $target_id) {
            $this->target_id = $target_id;
          }

        };
      }

    };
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
