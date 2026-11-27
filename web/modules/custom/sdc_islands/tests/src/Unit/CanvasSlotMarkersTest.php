<?php

declare(strict_types=1);

namespace Drupal\Tests\sdc_islands\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\sdc_islands\Twig\FrontendTwigExtension;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests Canvas' slot markers around an island's slots.
 *
 * Catches components in an island's slots that Canvas' editor cannot select
 * (no markers in the preview) and Canvas comments leaking into the live
 * output (markers without canvas_is_preview).
 */
#[CoversClass(FrontendTwigExtension::class)]
#[Group('sdc_islands')]
final class CanvasSlotMarkersTest extends UnitTestCase {

  /**
   * Only Canvas' preview wraps the declared slots, in Canvas' format.
   */
  public function testMarkersOnlyInCanvasPreview(): void {
    $method = new \ReflectionMethod(FrontendTwigExtension::class, 'canvasSlotMarkers');
    $child = ['#markup' => '<!-- canvas-start-child -->card<!-- canvas-end-child -->'];
    $slots = ['main_slot' => $child, 'other' => $child];
    $context = [
      'canvas_is_preview' => TRUE,
      'canvas_uuid' => 'parent-uuid',
      'canvas_slot_ids' => ['main_slot'],
    ];

    $wrapped = $method->invoke(NULL, $context, $slots);
    $this->assertSame('<!-- canvas-slot-start-parent-uuid/main_slot -->', (string) $wrapped['main_slot']['#prefix']);
    $this->assertSame('<!-- canvas-slot-end-parent-uuid/main_slot -->', (string) $wrapped['main_slot']['#suffix']);
    $this->assertSame($child, $wrapped['main_slot']['content']);
    // Not a Canvas slot: unchanged, like CanvasWrapperNode.
    $this->assertSame($child, $wrapped['other']);

    // Live output: Canvas passes canvas_is_preview FALSE.
    $this->assertSame($slots, $method->invoke(NULL, ['canvas_is_preview' => FALSE] + $context, $slots));
    // Rendered outside Canvas.
    $this->assertSame($slots, $method->invoke(NULL, [], $slots));
  }

}
