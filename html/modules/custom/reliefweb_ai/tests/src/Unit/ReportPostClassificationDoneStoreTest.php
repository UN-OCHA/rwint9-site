<?php

declare(strict_types=1);

namespace Drupal\Tests\reliefweb_ai\Unit;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\reliefweb_ai\Service\ReportPostClassificationDoneStore;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the per-request post-classification done store.
 */
#[CoversClass(ReportPostClassificationDoneStore::class)]
#[Group('reliefweb_ai')]
class ReportPostClassificationDoneStoreTest extends UnitTestCase {

  /**
   * Test mark and isDone for the same entity object.
   */
  public function testMarkAndIsDone(): void {
    $entity = $this->createMock(ContentEntityInterface::class);

    $this->assertFalse(ReportPostClassificationDoneStore::isDone($entity));
    ReportPostClassificationDoneStore::mark($entity);
    $this->assertTrue(ReportPostClassificationDoneStore::isDone($entity));
  }

  /**
   * Test different entity objects are tracked independently.
   */
  public function testDifferentEntitiesAreIndependent(): void {
    $entity_a = $this->createMock(ContentEntityInterface::class);
    $entity_b = $this->createMock(ContentEntityInterface::class);

    ReportPostClassificationDoneStore::mark($entity_a);

    $this->assertTrue(ReportPostClassificationDoneStore::isDone($entity_a));
    $this->assertFalse(ReportPostClassificationDoneStore::isDone($entity_b));
  }

}
