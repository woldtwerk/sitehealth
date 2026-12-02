<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_core\Unit;

use Drupal\sitehealth_core\Scan\ScoreDelta;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the change of a score to the run before it.
 *
 * The sign drives the colour of the card, so a sign change is a regression.
 */
#[Group('sitehealth_core')]
final class ScoreDeltaTest extends UnitTestCase {

  /**
   * The delta is text with a sign, or no delta without both sides.
   */
  public function testFormat(): void {
    $this->assertSame('+5', ScoreDelta::format('80.00', '75.00'));
    $this->assertSame('+0.5', ScoreDelta::format('80.50', '80.00'));
    $this->assertSame('+0.01', ScoreDelta::format('80.01', '80.00'));
    // U+2212, not the hyphen: it aligns with the numbers in most fonts.
    $this->assertSame("\u{2212}5", ScoreDelta::format('75.00', '80.00'));
    $this->assertSame("\u{2212}0.01", ScoreDelta::format('79.99', '80.00'));
    $this->assertSame("+5", ScoreDelta::format('80', '75'));

    // Rounding noise below half a hundredth is no change at all.
    $this->assertSame("±0", ScoreDelta::format('80.00', '80.00'));
    $this->assertSame("±0", ScoreDelta::format('80.004', '80.001'));

    // Without a score on either side there is no change.
    $this->assertNull(ScoreDelta::format(NULL, '80.00'));
    $this->assertNull(ScoreDelta::format('80.00', NULL));
    $this->assertNull(ScoreDelta::format('', '80.00'));
    $this->assertNull(ScoreDelta::format('80.00', ''));
  }

}
