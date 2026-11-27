<?php

declare(strict_types=1);

namespace Drupal\Tests\sdc_islands\Unit;

use Drupal\Core\Template\Attribute;
use Drupal\Tests\UnitTestCase;
use Drupal\sdc_islands\ClientDirective\ClientDirectivePluginManager;
use Drupal\sdc_islands\Component\ClientDirective;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

/**
 * Tests the client directive precedence against the directive plugins.
 *
 * The precedence is the risky part: it decides whether a component ships
 * JavaScript at all, and the same component can be placed with different
 * directives on one page. The accepted values are the plugin definitions, so
 * a directive another module declares in its client_directives.yml must work
 * like a shipped one. Rendering itself is covered by the demo page.
 *
 * @see \Drupal\sdc_islands\Component\ClientDirective
 */
#[CoversClass(ClientDirective::class)]
#[Group('sdc_islands')]
final class ClientDirectiveTest extends UnitTestCase {

  /**
   * The placement wins over the component's own default.
   */
  public function testPlacementBeatsComponentDefault(): void {
    $resolver = $this->resolver();
    $this->assertSame('visible', $resolver->resolve($this->definition('load'), new Attribute(['client:visible' => TRUE])));
  }

  /**
   * Without a placement, the component default applies; without both, NULL.
   */
  public function testComponentDefaultAndHtmlOnly(): void {
    $resolver = $this->resolver();
    $this->assertSame('idle', $resolver->resolve($this->definition('idle'), new Attribute()));
    $this->assertSame('idle', $resolver->resolve($this->definition('idle'), NULL));
    $this->assertNull($resolver->resolve([], new Attribute()));
    $this->assertNull($resolver->resolve($this->definition(''), NULL));
  }

  /**
   * A directive declared by another module is accepted from both places.
   */
  public function testDirectiveOfAnotherModuleIsAccepted(): void {
    $resolver = $this->resolver(['media']);
    $this->assertSame('media', $resolver->resolve([], new Attribute(['client:media' => TRUE])));
    $this->assertSame('media', $resolver->resolve($this->definition('media'), NULL));
  }

  /**
   * A misspelled placement attribute warns and lets the default apply.
   */
  public function testUnknownPlacementFallsBackToComponentDefault(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())
      ->method('warning')
      ->with(
        $this->stringContains('client directive'),
        $this->callback(static fn (array $context): bool => ($context['@value'] ?? NULL) === 'vissible'),
      );
    $resolver = $this->resolver([], $logger);
    $this->assertSame('load', $resolver->resolve($this->definition('load'), new Attribute(['client:vissible' => TRUE])));
  }

  /**
   * An unknown component default warns and leaves the component HTML only.
   */
  public function testUnknownComponentDefaultIsIgnored(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())
      ->method('warning')
      ->with(
        $this->stringContains('client directive'),
        $this->callback(static fn (array $context): bool => ($context['@value'] ?? NULL) === 'lazy'),
      );
    $this->assertNull($this->resolver([], $logger)->resolve($this->definition('lazy'), NULL));
  }

  /**
   * Builds the resolver over the shipped directives plus extra ones.
   *
   * @param list<string> $extra
   *   Directive IDs another module declares.
   * @param \Psr\Log\LoggerInterface|null $logger
   *   The logger the resolver is expected to use.
   */
  private function resolver(array $extra = [], ?LoggerInterface $logger = NULL): ClientDirective {
    $definitions = [];
    foreach (array_merge(['load', 'idle', 'visible', 'only'], $extra) as $id) {
      $definitions[$id] = ['id' => $id];
    }
    $directives = $this->createMock(ClientDirectivePluginManager::class);
    $directives->method('getDefinitions')->willReturn($definitions);
    $directives->method('hasDefinition')->willReturnCallback(static fn (string $id): bool => isset($definitions[$id]));
    return new ClientDirective($logger ?? $this->createMock(LoggerInterface::class), $directives);
  }

  /**
   * Builds a component definition with a default directive.
   *
   * @param string $client
   *   The configured thirdPartySettings.sdc_islands.client value; an empty
   *   string configures nothing.
   *
   * @return array<string, mixed>
   *   The plugin definition.
   */
  private function definition(string $client): array {
    if ($client === '') {
      return ['id' => 'sdc_islands:counter'];
    }
    return [
      'id' => 'sdc_islands:signal-counter',
      'thirdPartySettings' => ['sdc_islands' => ['client' => $client]],
    ];
  }

}
