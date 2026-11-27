<?php

declare(strict_types=1);

namespace Drupal\Tests\sdc_islands\Unit;

use Drupal\Core\Form\FormState;
use Drupal\Core\Site\Settings;
use Drupal\sdc_islands\Ssr\SidecarEndpoint;
use Drupal\sdc_islands\SsrRuntime\SsrRuntimeBase;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests sidecar endpoint validation in the runtime configuration form.
 *
 * Catches: malformed deployment-style unix:// values being saved and then
 * failing every render at runtime.
 */
#[CoversClass(SsrRuntimeBase::class)]
#[CoversClass(SidecarEndpoint::class)]
#[Group('sdc_islands')]
final class SsrRuntimeBaseTest extends UnitTestCase {

  /**
   * Accepts existing TCP URLs and absolute Unix paths, rejects malformed ones.
   */
  public function testSidecarEndpointValidation(): void {
    $runtime = new class([], 'test', [], $this->getConfigFactoryStub(), new Settings([])) extends SsrRuntimeBase {

      /**
       * {@inheritdoc}
       */
      protected function configName(): string {
        return 'sdc_islands_test.ssr_runtime';
      }

    };
    $runtime->setStringTranslation($this->getStringTranslationStub());

    $endpoints = [
      '' => TRUE,
      'http://127.0.0.1:3101' => TRUE,
      'https://sidecar.example.test/base' => TRUE,
      'unix:///tmp/sdc-islands-node.sock' => TRUE,
      'unix:///tmp/sdc-islands-node.sock/' => FALSE,
      "unix:///tmp/sdc-\nislands.sock" => FALSE,
      'unix://' => FALSE,
      'unix:///' => FALSE,
      'unix://tmp/sdc-islands-node.sock' => FALSE,
      'unix:/tmp/sdc-islands-node.sock' => FALSE,
      'unix:///tmp/sdc-islands-node.sock?other=1' => FALSE,
      'unix:///tmp/sdc-islands-node.sock#fragment' => FALSE,
      'tcp://127.0.0.1:3101' => FALSE,
    ];
    foreach ($endpoints as $endpoint => $valid) {
      $form = [];
      $form_state = new FormState();
      $form_state->setValue('sidecar_endpoint', $endpoint);
      $runtime->validateConfigurationForm($form, $form_state);
      $this->assertSame($valid, $form_state->getErrors() === [], $endpoint);
    }
  }

}
