<?php

declare(strict_types=1);

namespace Drupal\Tests\reliefweb_import\Unit;

use Drupal\reliefweb_import\Plugin\ReliefWebImporter\InoreaderImporter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests detection of placeholder titles for the Inoreader importer.
 */
#[CoversClass(InoreaderImporter::class)]
class InoreaderImporterPlaceholderTitleTest extends TestCase {

  /**
   * Placeholder titles are detected.
   */
  #[DataProvider('placeholderTitleProvider')]
  public function testIsPlaceholderTitleMatches(string $title): void {
    $this->assertTrue(InoreaderImporter::isPlaceholderTitle($title));
  }

  /**
   * Real report titles are not detected as placeholders.
   */
  #[DataProvider('realTitleProvider')]
  public function testIsPlaceholderTitleDoesNotMatch(string $title): void {
    $this->assertFalse(InoreaderImporter::isPlaceholderTitle($title));
  }

  /**
   * Empty and whitespace-only titles are not placeholders.
   */
  public function testIsPlaceholderTitleEmpty(): void {
    $this->assertFalse(InoreaderImporter::isPlaceholderTitle(''));
    $this->assertFalse(InoreaderImporter::isPlaceholderTitle('   '));
  }

  /**
   * Provides placeholder titles.
   */
  public static function placeholderTitleProvider(): array {
    return [
      'link https' => ['https://www.unicef.org/reports/annual-report'],
      'link http uppercase' => ['HTTP://example.org/report.pdf'],
      'link embedded in title' => ['Read more at https://example.org/report'],
      'error 403 forbidden' => ['403 Forbidden'],
      'error 403 lowercase' => ['403 forbidden'],
      'error 403 with spaces' => ['  403 Forbidden  '],
      'error just a moment' => ['Just a moment...'],
      'error 404 page not found' => ['404 error: page not found'],
      'error cloudflare 520' => ['unicef.org | 520: Web server is returning an unknown error'],
      'pdf prefix appeal code' => ['[pdf] MDRNG042ou1'],
      'pdf prefix file name' => ['[pdf] 20250624_ACAPS_Sudan_-_Anticipated_effects.pdf'],
      'pdf prefix uppercase' => ['[PDF] Some Report'],
      'bare pdf file name' => ['UNHCR Syria Protection Factsheet June 2026.pdf'],
    ];
  }

  /**
   * Provides real titles that must not be treated as placeholders.
   */
  public static function realTitleProvider(): array {
    return [
      'real title with pipe' => ['Cuba | Hurricane Melissa'],
      'real title with pipe and site' => ['Kenya Statistics Infographics | June 2025'],
      'real title with colon' => ['Sudan: More than 5,500 children displaced by escalating violence'],
      'real title with appeal code' => ['Nigeria | Acute malnutrition - Operation Update #1 (MDRNG042)'],
      'real title with number 403 elsewhere' => ['Afghanistan: 403 families receive assistance'],
      'real title mentioning pdf' => ['Guidance on writing a PDF accessibility report'],
      'real title with unknown word' => ['Lessons from an unknown outbreak'],
      'real title with 404 elsewhere' => ['Report 404 in Gaza'],
      'real title starting with just' => ['Just transition and climate finance in Africa'],
      'real title with 500 doses' => ['500 000 doses de vaccin contre le virus Ebola seront mises à la disposition des pays'],
    ];
  }

}
