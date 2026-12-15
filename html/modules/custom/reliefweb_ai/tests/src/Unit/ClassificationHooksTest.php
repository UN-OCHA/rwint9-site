<?php

declare(strict_types=1);

namespace Drupal\Tests\reliefweb_ai\Unit;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ocha_content_classification\Entity\ClassificationWorkflowInterface;
use Drupal\ocha_content_classification\Plugin\ClassifierPluginInterface;
use Drupal\reliefweb_ai\Hook\ClassificationHooks;
use Drupal\reliefweb_ai\Service\ReportAttachmentTextStore;
use Drupal\reliefweb_ai\Service\ReportContentFormatDetector;
use Drupal\reliefweb_ai\Service\ReportLanguageDetector;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests classification post-classify hooks and simulate form annotations.
 */
#[CoversClass(ClassificationHooks::class)]
#[Group('reliefweb_ai')]
class ClassificationHooksTest extends UnitTestCase {

  /**
   * Outcome note is appended to the matching simulated cell.
   */
  public function testAnnotateComparisonRow(): void {
    $rows = [
      [
        'Country',
        ['data' => ['#markup' => 'Stored country']],
        ['data' => ['#markup' => 'Simulated country']],
      ],
      [
        'Language',
        ['data' => ['#markup' => 'English']],
        ['data' => ['#markup' => 'French']],
      ],
    ];

    ClassificationHooks::annotateComparisonRow(
      $rows,
      'Language',
      new TranslatableMarkup('(detected)'),
    );

    $this->assertSame(['#markup' => 'Simulated country'], $rows[0][2]['data']);
    $this->assertSame(['#markup' => 'French'], $rows[1][2]['data']['value']);
    $this->assertSame('em', $rows[1][2]['data']['note']['#tag']);
    $this->assertInstanceOf(TranslatableMarkup::class, $rows[1][2]['data']['note']['#value']);
    $this->assertSame('(detected)', $rows[1][2]['data']['note']['#value']->getUntranslatedString());
  }

  /**
   * Post-classify runs format then language and clears the attachment store.
   */
  public function testPostClassifyEntityRunsFormatThenLanguageAndClearsStore(): void {
    $entity = $this->createMock(ContentEntityInterface::class);
    $entity->method('getEntityTypeId')->willReturn('node');
    $entity->method('bundle')->willReturn('report');

    $workflow = $this->createMock(ClassificationWorkflowInterface::class);

    $classifier = new class() implements ClassifierPluginInterface {

      /**
       * {@inheritdoc}
       */
      public function classifyEntity(ContentEntityInterface $entity, ClassificationWorkflowInterface $workflow): ?array {
        return NULL;
      }

      /**
       * {@inheritdoc}
       */
      public function validateEntity(ContentEntityInterface $entity): bool {
        return TRUE;
      }

      /**
       * Plugin ID used by post-classify gating.
       */
      public function getPluginId(): string {
        return 'inference';
      }

    };

    $format_detector = $this->createMock(ReportContentFormatDetector::class);
    $format_detector->expects($this->once())
      ->method('updateContentFormat')
      ->with($entity)
      ->willReturn(['field_content_format']);

    $language_detector = $this->createMock(ReportLanguageDetector::class);
    $language_detector->expects($this->once())
      ->method('updateLanguage')
      ->with($entity)
      ->willReturn(['field_language']);

    $store = $this->createMock(ReportAttachmentTextStore::class);
    $store->expects($this->once())
      ->method('clearForEntity')
      ->with($entity);

    $hooks = new ClassificationHooks(
      $language_detector,
      $format_detector,
      $store,
    );

    $fields = $hooks->postClassifyEntity(
      $entity,
      $workflow,
      $classifier,
      [],
      [],
    );

    $this->assertSame(['field_content_format', 'field_language'], $fields);
  }

}
