<?php

declare(strict_types=1);

namespace Drupal\Tests\reliefweb_ai\Unit;

use Drupal\reliefweb_ai\Enum\ContentFormatTermKey;
use Drupal\reliefweb_ocha_ai_helper\Enum\ContentFormatLabel;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests ContentFormatTermKey ↔ ContentFormatLabel mapping.
 */
#[CoversClass(ContentFormatTermKey::class)]
#[Group('reliefweb_ai')]
class ContentFormatTermKeyTest extends UnitTestCase {

  /**
   * Every helper label maps to a matching term key (11 formats).
   */
  public function testFromLabelCoversAllCases(): void {
    $labels = ContentFormatLabel::cases();
    $this->assertCount(11, $labels);

    foreach ($labels as $label) {
      $key = ContentFormatTermKey::fromLabel($label);
      $this->assertSame($label->name, $key->name);
    }

    $this->assertCount(11, ContentFormatTermKey::cases());
  }

}
