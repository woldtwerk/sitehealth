<?php

declare(strict_types=1);

namespace Drupal\Tests\importmap_polyfill\Unit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Asset\AssetQueryStringInterface;
use Drupal\Core\Asset\LibrariesDirectoryFileFinder;
use Drupal\Core\Asset\LibraryDiscoveryInterface;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\Extension\ExtensionPathResolver;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\Core\Theme\ActiveTheme;
use Drupal\Core\Theme\ThemeManagerInterface;
use Drupal\Core\Url;
use Drupal\importmap_polyfill\ImportMapBuilder;
use Drupal\importmap_polyfill\ImportMapRenderer;
use Drupal\importmap_polyfill\LibraryImportMapProcessor;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * Builds and renders the page import map from library definitions.
 *
 * Catches: a conflict won by the wrong extension (merge order is core, then
 * modules by machine name), a version-only difference reported as a conflict,
 * sources or scopes resolved against the wrong base, and a prefix entry that
 * gets a query string (browsers drop it, see ImportMapRenderer).
 *
 * @coversDefaultClass \Drupal\importmap_polyfill\ImportMapBuilder
 * @group importmap_polyfill
 */
final class ImportMapBuilderTest extends UnitTestCase {

  /**
   * Merges two modules' libraries and renders the browser map.
   */
  public function testBuildAndRender(): void {
    $libraries = [
      'core' => [],
      'alpha' => [
        'lib' => [
          'version' => '1.0',
          'importmap' => [
            'imports' => [
              'foo' => 'js/foo.js',
              'pkg/' => 'js/pkg/',
              'stream' => 'public://vendor/stream.js',
            ],
            'scopes' => ['js/v1/' => ['foo' => ['path' => 'js/foo-v1.js', 'cache' => FALSE]]],
          ],
        ],
        // Same file under another library version: not a conflict.
        'dup' => ['version' => '2.0', 'importmap' => ['imports' => ['foo' => 'js/foo.js']]],
      ],
      'beta' => [
        'lib' => [
          'importmap' => [
            'imports' => [
              'foo' => 'js/other.js',
              'cdn' => 'https://cdn.example.com/m.js',
            ],
          ],
        ],
      ],
      'olivero' => [],
    ];
    $discovery = $this->createMock(LibraryDiscoveryInterface::class);
    $discovery->method('getLibrariesByExtension')->willReturnCallback(fn(string $extension) => $libraries[$extension]);

    $module_handler = $this->createMock(ModuleHandlerInterface::class);
    // Install order differs from the machine name order the merge uses.
    $module_handler->method('getModuleList')->willReturn(['beta' => NULL, 'alpha' => NULL]);
    $theme_manager = $this->createMock(ThemeManagerInterface::class);
    $theme_manager->method('getActiveTheme')->willReturn(new ActiveTheme(['name' => 'olivero']));
    $path_resolver = $this->createMock(ExtensionPathResolver::class);
    $path_resolver->method('getPath')->willReturnCallback(fn(string $type, string $name) => "{$type}s/$name");
    $stream_wrappers = $this->createMock(StreamWrapperManagerInterface::class);
    $stream_wrappers->method('isValidUri')->willReturnCallback(fn(string $uri) => str_starts_with($uri, 'public://'));

    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(123);

    // Logged once: later calls are served from the cache.
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('error')->with(
      $this->anything(),
      $this->callback(
        fn(array $context) => $context['@key'] === 'foo'
          && $context['@winner'] === 'alpha/lib'
          && $context['@library'] === 'beta/lib'
      ),
    );

    $builder = new ImportMapBuilder(
      $discovery,
      $module_handler,
      $theme_manager,
      $this->createMock(StateInterface::class),
      new MemoryBackend($time),
      $logger,
      new LibraryImportMapProcessor($this->createMock(LibrariesDirectoryFileFinder::class), $stream_wrappers),
      $path_resolver,
    );

    $file_url_generator = $this->createMock(FileUrlGeneratorInterface::class);
    $file_url_generator->method('generate')->willReturnCallback(function (string $uri): Url {
      $url = $this->createMock(Url::class);
      $url->method('toString')->willReturn('/' . str_replace('public://', 'files/', $uri));
      return $url;
    });
    $query_string = $this->createMock(AssetQueryStringInterface::class);
    $query_string->method('get')->willReturn('abc');
    $renderer = new ImportMapRenderer($file_url_generator, $query_string, $time);

    $this->assertSame([
      'imports' => [
        'foo' => '/modules/alpha/js/foo.js?v=1.0',
        'pkg/' => '/modules/alpha/js/pkg/',
        'stream' => '/files/vendor/stream.js?v=1.0',
        'cdn' => 'https://cdn.example.com/m.js',
      ],
      'scopes' => [
        '/modules/alpha/js/v1/' => ['foo' => '/modules/alpha/js/foo-v1.js?123'],
      ],
    ], $renderer->toArray($builder->getImportMap()));
    $this->assertSame('alpha/lib', $builder->getProvenance()['imports']['foo']);
    $this->assertSame('beta/lib', $builder->getProvenance()['imports']['cdn']);
  }

}
