<?php

declare(strict_types=1);

namespace Drupal\Tests\reliefweb_mcp\Unit;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\ConditionInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Field\FieldItemList;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\reliefweb_api\Services\ReliefWebApiClient;
use Drupal\reliefweb_mcp\Plugin\mcp_server\Tool\OrganizationTool;
use Drupal\taxonomy\TermInterface;
use Drupal\Tests\UnitTestCase;
use Mcp\Server\ClientGateway;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests organization search pagination.
 */
#[CoversClass(OrganizationTool::class)]
#[Group('reliefweb_mcp')]
class OrganizationToolTest extends UnitTestCase {

  /**
   * Tests exact matches are prioritized across pages.
   */
  public function testExactMatchesBeforePagination(): void {
    $terms = [];
    foreach ([
      1 => ['Alpha partial', 'ABC extra', TRUE],
      2 => ['Bravo exact', 'abc', TRUE],
      3 => ['Charlie exact', 'ABC', TRUE],
      4 => ['Delta partial', 'other', TRUE],
      5 => ['Echo inaccessible', 'ABC', FALSE],
    ] as $id => [$label, $short_name, $access]) {
      $field = $this->createMock(FieldItemList::class);
      $field->method('__isset')->willReturn(TRUE);
      $field->method('__get')->willReturn($short_name);

      $empty_field = $this->createMock(FieldItemList::class);
      $empty_field->method('__isset')->willReturn(FALSE);

      $term = $this->createMock(TermInterface::class);
      $term->method('id')->willReturn($id);
      $term->method('label')->willReturn($label);
      $term->method('access')->willReturn($access);
      $term->method('get')->willReturnCallback(static fn ($name) => $name === 'field_shortname' ? $field : $empty_field);
      $terms[$id] = $term;
    }

    $condition = $this->createMock(ConditionInterface::class);
    $condition->method('condition')->willReturnSelf();
    $query = $this->createMock(QueryInterface::class);
    $query->method('accessCheck')->willReturnSelf();
    $query->method('condition')->willReturnSelf();
    $query->method('sort')->willReturnSelf();
    $query->method('orConditionGroup')->willReturn($condition);
    $query->expects($this->never())->method('range');
    $query->method('execute')->willReturn(array_keys($terms));

    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('getQuery')->willReturn($query);
    $storage->method('loadMultiple')->willReturn($terms);
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->method('getStorage')->with('taxonomy_term')->willReturn($storage);

    $tool = new OrganizationTool(
      [],
      'reliefweb_organizations',
      [],
      $this->createMock(AccountProxyInterface::class),
      $manager,
      $this->createMock(ReliefWebApiClient::class),
    );
    $gateway = (new \ReflectionClass(ClientGateway::class))->newInstanceWithoutConstructor();

    foreach ([
      [0, 1, ['2'], 'One organization found.'],
      [1, 2, ['3', '1'], '2 organizations found.'],
      [3, 1, ['4'], 'One organization found.'],
      [4, 1, [], 'No organizations found.'],
      [0, 0, [], 'No organizations found.'],
    ] as [$offset, $limit, $ids, $message]) {
      $result = $tool->execute(['name' => 'ABC', 'offset' => $offset, 'limit' => $limit], $gateway);
      $this->assertTrue($result['success']);
      $this->assertSame($ids, array_column($result['data'], 'id'));
      $this->assertSame($message, $result['message']);
    }
  }

}
