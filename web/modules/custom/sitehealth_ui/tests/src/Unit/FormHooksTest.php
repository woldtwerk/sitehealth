<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_ui\Unit;

use Drupal\Core\Form\FormState;
use Drupal\sitehealth_ui\Hook\FormHooks;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests which forms become htmx forms.
 *
 * @group sitehealth_ui
 */
class FormHooksTest extends UnitTestCase {

  /**
   * A processed form as FormBuilder hands it to #after_build.
   *
   * @return array<string, mixed>
   *   The form.
   */
  private function form(): array {
    return [
      '#type' => 'form',
      '#method' => 'post',
      '#action' => 'form_action_p_pvdeGsVG5zNF_XLGPTvYSKCf43t8qZYSwcfZl2uzM',
      '#attributes' => [],
      'name' => ['#type' => 'textfield'],
      'form_build_id' => ['#type' => 'hidden', '#attributes' => ['data-hx-swap-oob' => 'outerHTML:input']],
    ];
  }

  /**
   * A plain form gets the attributes, and keeps its form_build_id input.
   */
  public function testPlainFormIsOptedIn(): void {
    $form = FormHooks::afterBuild($this->form(), new FormState());
    $this->assertSame([
      'hx-post' => $this->form()['#action'],
      'hx-target' => '#main',
      'hx-swap' => 'innerHTML transition:true',
    ], $form['#attributes']);
    $this->assertSame(['#type' => 'hidden', '#attributes' => []], $form['form_build_id']);

    $form['#action'] = '/projects/add';
    $form['#attributes'] = [];
    $this->assertSame('/projects/add', FormHooks::afterBuild($form, new FormState())['#attributes']['hx-post'] ?? NULL);
  }

  /**
   * Multipart, file, Ajax, GET, foreign actions and the opt-out stay normal.
   *
   * @param array<string, mixed> $extra
   *   Added to (or overriding) the plain form.
   */
  #[DataProvider('excludedProvider')]
  public function testExcludedFormsStayNormal(array $extra): void {
    $form = $extra + $this->form();
    $result = FormHooks::afterBuild($form, new FormState());
    $this->assertIsArray($result['#attributes']);
    $this->assertArrayNotHasKey('hx-post', $result['#attributes']);
  }

  /**
   * The cases.
   *
   * @return array<string, array{array<string, mixed>}>
   *   The additions.
   */
  public static function excludedProvider(): array {
    return [
      'multipart' => [['#attributes' => ['enctype' => 'multipart/form-data']]],
      'file element' => [['upload' => ['#type' => 'file']]],
      'managed file nested' => [['wrap' => ['inner' => ['#type' => 'managed_file']]]],
      'ajax element' => [['wrap' => ['btn' => ['#type' => 'submit', '#ajax' => ['callback' => 'x']]]]],
      'get form' => [['#method' => 'get']],
      'external action' => [['#action' => 'https://example.com/x']],
      'protocol relative action' => [['#action' => '//example.com/x']],
      'opt-out' => [['#sitehealth_ui_htmx' => FALSE]],
    ];
  }

}
