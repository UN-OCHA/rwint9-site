<?php

declare(strict_types=1);

namespace Drupal\Tests\reliefweb_ai\Unit;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\ocha_content_classification\Service\ContentEntityClassifierInterface;
use Drupal\reliefweb_ai\Dto\ReportContentFormatDetectionResult;
use Drupal\reliefweb_ai\Dto\ReportLanguageDetectionResult;
use Drupal\reliefweb_ai\Enum\ContentFormatDetectionSource;
use Drupal\reliefweb_ai\Enum\LanguageDetectionSample;
use Drupal\reliefweb_ai\Enum\LanguageDetectionSource;
use Drupal\reliefweb_ai\Service\ContentEntityClassifierDecorator;
use Drupal\reliefweb_ai\Service\ReportAttachmentTextStore;
use Drupal\reliefweb_ai\Service\ReportContentFormatDetector;
use Drupal\reliefweb_ai\Service\ReportLanguageDetector;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests simulation decoration for report post-classification heuristics.
 */
#[CoversClass(ContentEntityClassifierDecorator::class)]
#[Group('reliefweb_ai')]
class ContentEntityClassifierDecoratorTest extends UnitTestCase {

  /**
   * Language and format detection run on successful report simulations.
   */
  public function testSimulateClassificationRunsHeuristicsForReports(): void {
    $language_field = new class() {

      /**
       * Language term ID.
       */
      // phpcs:ignore Drupal.NamingConventions.ValidVariableName.LowerCamelName
      public mixed $target_id = 111;

      /**
       * Check if the language field is empty.
       */
      public function isEmpty(): bool {
        return $this->target_id === NULL || $this->target_id === '';
      }

    };

    $format_field = new class() {

      /**
       * Content format term ID.
       */
      // phpcs:ignore Drupal.NamingConventions.ValidVariableName.LowerCamelName
      public mixed $target_id = 8;

      /**
       * Check if the format field is empty.
       */
      public function isEmpty(): bool {
        return $this->target_id === NULL || $this->target_id === '';
      }

    };

    $simulated = $this->createMock(ContentEntityInterface::class);
    $simulated->method('getEntityTypeId')->willReturn('node');
    $simulated->method('bundle')->willReturn('report');
    $simulated->method('hasField')->willReturnCallback(static function (string $field_name): bool {
      return in_array($field_name, ['field_language', 'field_content_format', 'field_file'], TRUE);
    });
    $simulated->method('get')->willReturnCallback(static function (string $field_name) use ($language_field, $format_field) {
      return match ($field_name) {
        'field_language' => $language_field,
        'field_content_format' => $format_field,
        default => NULL,
      };
    });
    $simulated->expects($this->exactly(3))
      ->method('set')
      ->willReturnCallback(static function (string $name, mixed $value) use ($language_field, $format_field, $simulated) {
        if ($name === 'field_language') {
          $language_field->target_id = $value;
        }
        if ($name === 'field_content_format') {
          $format_field->target_id = $value;
        }
        return $simulated;
      });

    $inner = $this->createMock(ContentEntityClassifierInterface::class);
    $inner->expects($this->once())
      ->method('simulateClassification')
      ->willReturn([
        'success' => TRUE,
        'updated_fields' => ['title', 'field_country'],
        'simulated' => $simulated,
      ]);

    $language_outcome = new ReportLanguageDetectionResult(
      termId: 269,
      code: 'ot',
      source: LanguageDetectionSource::DefaultNone,
      detectedCode: NULL,
      sampleSource: LanguageDetectionSample::None,
    );

    $format_outcome = new ReportContentFormatDetectionResult(
      termId: 11,
      source: ContentFormatDetectionSource::UnSymbol,
      matchedSymbol: 'A/HRC/60/22',
    );

    $language_detector = $this->createMock(ReportLanguageDetector::class);
    $language_detector->expects($this->once())
      ->method('resolveLanguage')
      ->with($simulated)
      ->willReturn($language_outcome);

    $format_detector = $this->createMock(ReportContentFormatDetector::class);
    $format_detector->expects($this->once())
      ->method('resolveContentFormat')
      ->with($simulated)
      ->willReturn($format_outcome);

    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->expects($this->once())
      ->method('clearForEntity')
      ->with($simulated);

    $decorator = new ContentEntityClassifierDecorator(
      $inner,
      $language_detector,
      $format_detector,
      $store,
    );
    $entity = $this->createMock(ContentEntityInterface::class);
    $result = $decorator->simulateClassification($entity);

    $this->assertTrue($result['success']);
    $this->assertSame($simulated, $result['simulated']);
    $this->assertSame($language_outcome, $result['language_detection']);
    $this->assertSame($format_outcome, $result['content_format_detection']);
    $this->assertSame(269, $language_field->target_id);
    $this->assertSame(11, $format_field->target_id);
    $this->assertContains('field_language', $result['updated_fields']);
    $this->assertContains('field_content_format', $result['updated_fields']);
    $this->assertContains('title', $result['updated_fields']);
    $this->assertContains('field_country', $result['updated_fields']);
  }

  /**
   * Missed format detection keeps the classifier content format value.
   */
  public function testSimulateClassificationPreservesFormatOnMiss(): void {
    $language_field = new class() {

      /**
       * Language term ID.
       */
      // phpcs:ignore Drupal.NamingConventions.ValidVariableName.LowerCamelName
      public mixed $target_id = 111;

      /**
       * Check if the language field is empty.
       */
      public function isEmpty(): bool {
        return $this->target_id === NULL || $this->target_id === '';
      }

    };

    $format_field = new class() {

      /**
       * Content format term ID.
       */
      // phpcs:ignore Drupal.NamingConventions.ValidVariableName.LowerCamelName
      public mixed $target_id = 8;

      /**
       * Check if the format field is empty.
       */
      public function isEmpty(): bool {
        return $this->target_id === NULL || $this->target_id === '';
      }

    };

    $simulated = $this->createMock(ContentEntityInterface::class);
    $simulated->method('getEntityTypeId')->willReturn('node');
    $simulated->method('bundle')->willReturn('report');
    $simulated->method('hasField')->willReturnCallback(static function (string $field_name): bool {
      return in_array($field_name, ['field_language', 'field_content_format', 'field_file'], TRUE);
    });
    $simulated->method('get')->willReturnCallback(static function (string $field_name) use ($language_field, $format_field) {
      return match ($field_name) {
        'field_language' => $language_field,
        'field_content_format' => $format_field,
        default => NULL,
      };
    });
    $simulated->expects($this->exactly(2))
      ->method('set')
      ->willReturnCallback(static function (string $name, mixed $value) use ($language_field, $simulated) {
        if ($name === 'field_language') {
          $language_field->target_id = $value;
        }
        return $simulated;
      });

    $inner = $this->createMock(ContentEntityClassifierInterface::class);
    $inner->expects($this->once())
      ->method('simulateClassification')
      ->willReturn([
        'success' => TRUE,
        'updated_fields' => ['title'],
        'simulated' => $simulated,
      ]);

    $language_outcome = new ReportLanguageDetectionResult(
      termId: 269,
      code: 'ot',
      source: LanguageDetectionSource::DefaultNone,
      detectedCode: NULL,
      sampleSource: LanguageDetectionSample::None,
    );

    $language_detector = $this->createMock(ReportLanguageDetector::class);
    $language_detector->expects($this->once())
      ->method('resolveLanguage')
      ->with($simulated)
      ->willReturn($language_outcome);

    $format_miss = new ReportContentFormatDetectionResult(
      termId: NULL,
      source: ContentFormatDetectionSource::None,
      detail: 'no preview',
    );

    $format_detector = $this->createMock(ReportContentFormatDetector::class);
    $format_detector->expects($this->once())
      ->method('resolveContentFormat')
      ->with($simulated)
      ->willReturn($format_miss);

    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->expects($this->once())
      ->method('clearForEntity')
      ->with($simulated);

    $decorator = new ContentEntityClassifierDecorator(
      $inner,
      $language_detector,
      $format_detector,
      $store,
    );
    $entity = $this->createMock(ContentEntityInterface::class);
    $result = $decorator->simulateClassification($entity);

    $this->assertTrue($result['success']);
    $this->assertSame($format_miss, $result['content_format_detection']);
    $this->assertSame($language_outcome, $result['language_detection']);
    $this->assertSame(8, $format_field->target_id);
    $this->assertSame(269, $language_field->target_id);
    $this->assertContains('field_content_format', $result['updated_fields']);
    $this->assertContains('field_language', $result['updated_fields']);
  }

  /**
   * Non-report simulations are left unchanged.
   */
  public function testSimulateClassificationSkipsNonReports(): void {
    $simulated = $this->createMock(ContentEntityInterface::class);
    $simulated->method('getEntityTypeId')->willReturn('node');
    $simulated->method('bundle')->willReturn('job');

    $inner = $this->createMock(ContentEntityClassifierInterface::class);
    $inner->expects($this->once())
      ->method('simulateClassification')
      ->willReturn([
        'success' => TRUE,
        'updated_fields' => ['title'],
        'simulated' => $simulated,
      ]);

    $language_detector = $this->createMock(ReportLanguageDetector::class);
    $language_detector->expects($this->never())->method('resolveLanguage');

    $format_detector = $this->createMock(ReportContentFormatDetector::class);
    $format_detector->expects($this->never())->method('resolveContentFormat');

    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->expects($this->never())->method('clearForEntity');

    $decorator = new ContentEntityClassifierDecorator(
      $inner,
      $language_detector,
      $format_detector,
      $store,
    );
    $entity = $this->createMock(ContentEntityInterface::class);
    $result = $decorator->simulateClassification($entity);

    $this->assertSame(['title'], $result['updated_fields']);
  }

  /**
   * Failed simulations do not run heuristics.
   */
  public function testSimulateClassificationSkipsFailures(): void {
    $inner = $this->createMock(ContentEntityClassifierInterface::class);
    $inner->expects($this->once())
      ->method('simulateClassification')
      ->willReturn([
        'success' => FALSE,
        'error' => 'boom',
      ]);

    $language_detector = $this->createMock(ReportLanguageDetector::class);
    $language_detector->expects($this->never())->method('resolveLanguage');

    $format_detector = $this->createMock(ReportContentFormatDetector::class);
    $format_detector->expects($this->never())->method('resolveContentFormat');

    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->expects($this->never())->method('clearForEntity');

    $decorator = new ContentEntityClassifierDecorator(
      $inner,
      $language_detector,
      $format_detector,
      $store,
    );
    $entity = $this->createMock(ContentEntityInterface::class);
    $result = $decorator->simulateClassification($entity);

    $this->assertFalse($result['success']);
  }

}
