<?php

declare(strict_types=1);

namespace Drupal\Tests\reliefweb_utility\Unit;

use Drupal\reliefweb_utility\Helpers\UnDocumentSymbolHelper;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests UN document symbol matching.
 */
#[CoversClass(UnDocumentSymbolHelper::class)]
#[Group('reliefweb_utility')]
class UnDocumentSymbolHelperTest extends UnitTestCase {

  /**
   * Test findInText().
   *
   * @param string $text
   *   Input text.
   * @param list<string> $expected
   *   Expected symbols.
   */
  #[DataProvider('providerFindInText')]
  public function testFindInText(string $text, array $expected): void {
    $this->assertSame($expected, UnDocumentSymbolHelper::findInText($text));
  }

  /**
   * Cases for findInText().
   *
   * @return array<string, array{0: string, 1: list<string>}>
   *   Test cases.
   */
  public static function providerFindInText(): array {
    return [
      'ods hrc' => ['A/HRC/60/22', ['A/HRC/60/22']],
      'ods security council' => ['S/2025/706', ['S/2025/706']],
      'ods with crp' => ['A/HRC/61/CRP.1', ['A/HRC/61/CRP.1']],
      'ods ga' => ['A/80/337', ['A/80/337']],
      'combined en-dash' => ['A/80/556–S/2025/789', ['A/80/556-S/2025/789']],
      'committee coag' => ['COAG:LI/4/2026/4', ['COAG:LI/4/2026/4']],
      'unctad with parens' => ['TD/B/EX(68)/4', ['TD/B/EX(68)/4']],
      'peacebuilding' => ['PBC/2/BDI/7', ['PBC/2/BDI/7']],
      'unfpa country programme' => ['DP/FPA/CPD/SSD/2', ['DP/FPA/CPD/SSD/2']],
      'climate framework' => ['FCCC/SBSTA/2018/3', ['FCCC/SBSTA/2018/3']],
      'enforced disappearance' => ['CED/C/IRQ/1', ['CED/C/IRQ/1']],
      'icc assembly' => ['ICC-ASP/8/45', ['ICC-ASP/8/45']],
      'security council meeting' => ['S/PV.6949', ['S/PV.6949']],
      'un women' => ['UNW/2021/6', ['UNW/2021/6']],
      'who african region' => ['AFR/RC66/13', ['AFR/RC66/13']],
      'who western pacific' => ['WPR/RC66/5', ['WPR/RC66/5']],
      'daesh noise ignored' => ["Da'esh/Islamic State (S/2018/1031)", ['S/2018/1031']],
      'language tag ignored' => ['Report [EN/AR]', []],
      'single slash fragment ignored' => ['A/59', []],
      'distr general ignored' => ['Distr.: General', []],
      'lone letter ignored' => ['E', []],
      'empty' => ['', []],
    ];
  }

  /**
   * Header-band detection uses top-N lines and finds symbols below old %.
   */
  public function testFindInPageSpansTopLines(): void {
    $spans = [
      [
        'text' => 'United Nations',
        'x' => 50.0,
        'y' => 40.0,
        'w' => 100.0,
        'h' => 12.0,
        'size' => 12.0,
      ],
      [
        'text' => 'banner',
        'x' => 50.0,
        'y' => 55.0,
        'w' => 80.0,
        'h' => 10.0,
        'size' => 10.0,
      ],
      [
        'text' => 'Human Rights Council',
        'x' => 50.0,
        'y' => 200.0,
        'w' => 200.0,
        'h' => 12.0,
        'size' => 12.0,
      ],
      [
        'text' => 'A/HRC/60/CRP.7',
        'x' => 400.0,
        'y' => 220.0,
        'w' => 120.0,
        'h' => 12.0,
        'size' => 12.0,
      ],
    ];

    $this->assertSame(
      ['A/HRC/60/CRP.7'],
      UnDocumentSymbolHelper::findInPageSpans($spans, 8),
    );
  }

  /**
   * DetectInPageSpans returns header diagnostics.
   */
  public function testDetectInPageSpans(): void {
    $spans = [
      [
        'text' => 'April 2026',
        'x' => 50.0,
        'y' => 30.0,
        'w' => 80.0,
        'h' => 10.0,
        'size' => 10.0,
      ],
      [
        'text' => 'COAG:LI/4/2026/4',
        'x' => 400.0,
        'y' => 45.0,
        'w' => 120.0,
        'h' => 12.0,
        'size' => 12.0,
      ],
    ];

    $result = UnDocumentSymbolHelper::detectInPageSpans($spans, 8);
    $this->assertSame(['COAG:LI/4/2026/4'], $result['symbols']);
    $this->assertSame(['COAG:LI/4/2026/4'], $result['page_symbols']);
    $this->assertCount(2, $result['header_lines']);
  }

}
