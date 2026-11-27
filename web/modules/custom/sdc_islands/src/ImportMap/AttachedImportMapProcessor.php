<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\ImportMap;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Render\AttachmentsInterface;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\Render\AttachmentsResponseProcessorInterface;
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\Render\HtmlResponse;
use Drupal\Core\Render\Markup;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Form\EnforcedResponseException;

/**
 * Merges #attached['import_maps'] into the page's one import map.
 *
 * Every full HTML page gets the entries of all renderers (ImportMap::get()
 * without a renderer), whether or not it has islands: a page's import map
 * cannot change, and islands that htmx or BigPipe swap in later (their
 * attachments are dropped, below) resolve against it. The page is cached with
 * ImportMap::getCacheableMetadata(), which the map's entries depend on.
 *
 * Islands attach ImportMap::get() per element, so a renderer can add entries
 * that are not library entries (hook_sdc_islands_import_map_alter()). Core
 * knows no such attachment type, and browsers apply only one
 * <script type="importmap">. This decorator sits between importmap_polyfill's
 * processor (outer, it put the page map into #attached['html_head'] under
 * 'importmap') and any processor of the same attachment that a framework adds
 * itself (inner, it sees no 'import_maps' afterwards). Attached entries win.
 *
 * It preloads the static module graph of the modules the page's islands start
 * (#attached['sdc_islands_modules'], see IslandModules), resolved through the
 * merged map (ModuleGraph). Modules already preloaded (the island module, its
 * shared chunks, the polyfill's library entries) and the started modules
 * themselves are left out. The rest of the map is not preloaded: a map can
 * hold many entries a page never imports.
 *
 * Responses without a head placeholder (htmx fragments, BigPipe replacements)
 * are merged into a page that already has its map, so both attachments are
 * dropped there.
 *
 * Placeholders (lazy builders, rendered by core's processor, which is the
 * inner one) can contain islands: their `import_maps` and `sdc_islands_modules`
 * would bubble up after this decorator consumed the two, and core throws on
 * attachment types it does not know. So the placeholders are rendered first,
 * the way core does it, and the attachments are processed afterwards: the
 * islands of a placeholder get their module preloads like any other island.
 *
 * Remove this once every renderer registers its entries through
 * hook_importmap_alter() of core's import map API.
 */
final class AttachedImportMapProcessor implements AttachmentsResponseProcessorInterface {

  public function __construct(
    private readonly AttachmentsResponseProcessorInterface $inner,
    private readonly ImportMap $importMap,
    private readonly ModuleGraph $moduleGraph,
    private readonly RendererInterface $renderer,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function processAttachments(AttachmentsInterface $response) {
    if ($response instanceof HtmlResponse) {
      try {
        $response = $this->renderPlaceholders($response);
      }
      catch (EnforcedResponseException $e) {
        return $e->getResponse();
      }
    }
    /** @var array{import_maps?: array<string, mixed>, sdc_islands_modules?: mixed, html_response_attachment_placeholders?: array<string, mixed>, html_head?: list<array{0: array<string, mixed>, 1: string}>, html_head_link?: list<array<int, mixed>>} $attachments */
    $attachments = $response->getAttachments();
    $full_page = !empty($attachments['html_response_attachment_placeholders']['head']);
    if ($full_page || isset($attachments['import_maps']) || isset($attachments['sdc_islands_modules'])) {
      // Core rejects attachment types it does not know.
      $modules = \is_array($attachments['sdc_islands_modules'] ?? NULL) ? $attachments['sdc_islands_modules'] : [];
      unset($attachments['sdc_islands_modules']);
      $attached = self::normalize(\is_array($attachments['import_maps'] ?? NULL) ? $attachments['import_maps'] : []);
      unset($attachments['import_maps']);
      if ($full_page) {
        $this->mergeIntoHead($attachments, $attached, array_values(array_unique(array_filter($modules, \is_string(...)))));
        if ($response instanceof CacheableResponseInterface) {
          $response->addCacheableDependency($this->importMap->getCacheableMetadata());
        }
      }
      $response->setAttachments($attachments);
    }
    return $this->inner->processAttachments($response);
  }

  /**
   * Renders the response's placeholders, as core's processor does first.
   *
   * @see \Drupal\Core\Render\HtmlResponseAttachmentsProcessor::renderPlaceholders()
   */
  private function renderPlaceholders(HtmlResponse $response): HtmlResponse {
    $build = [
      '#markup' => Markup::create($response->getContent()),
      '#attached' => $response->getAttachments(),
    ];
    $this->renderer->renderRoot($build);
    $bubbled = BubbleableMetadata::createFromRenderArray($build);
    return $response
      ->setContent($build['#markup'])
      ->addCacheableDependency($bubbled)
      ->setAttachments($bubbled->getAttachments());
  }

  /**
   * Puts the merged map into the 'importmap' head element, first in the head.
   *
   * Then preloads the static imports of the started modules.
   *
   * @param array{html_head?: list<array{0: array<string, mixed>, 1: string}>, html_head_link?: list<array<int, mixed>>} $attachments
   *   The response attachments, by reference.
   * @param array{imports: array<string, string>, scopes: array<string, array<string, string>>} $attached
   *   The attached map, normalized.
   * @param list<string> $modules
   *   The URLs of the modules the page's islands start, unique.
   */
  private function mergeIntoHead(array &$attachments, array $attached, array $modules): void {
    $page = $this->importMap->get();
    $map = $page;
    $map['imports'] = $attached['imports'] + $page['imports'];
    foreach ($attached['scopes'] as $scope => $entries) {
      $map['scopes'][$scope] = $entries + ($page['scopes'][$scope] ?? []);
    }
    if (array_filter($map) === []) {
      // An empty object is no import map; a site without entries has none.
      return;
    }
    $element = [
      '#type' => 'html_tag',
      '#tag' => 'script',
      '#value' => Json::encode(array_filter($map)),
      '#attributes' => ['type' => 'importmap'],
    ];

    $attachments['html_head'] ??= [];
    $replaced = FALSE;
    foreach ($attachments['html_head'] as &$item) {
      if ($item[1] === 'importmap') {
        $item[0] = $element;
        $replaced = TRUE;
      }
    }
    unset($item);
    if (!$replaced) {
      // The page map is empty: the merged map still has to come first.
      array_unshift($attachments['html_head'], [$element, 'importmap']);
    }

    if ($modules === []) {
      return;
    }
    // Preloaded already: html_head elements (the polyfill's under
    // 'modulepreload:PATH', the island module's shared chunks under
    // 'asset_pipeline_preload:URL') and html_head_link (the island module).
    $preloaded = [];
    foreach ($attachments['html_head'] as $item) {
      $link = $item[0]['#attributes'] ?? NULL;
      if (\is_array($link) && ($link['rel'] ?? NULL) === 'modulepreload' && \is_string($link['href'] ?? NULL)) {
        $preloaded[$link['href']] = TRUE;
      }
    }
    foreach ($attachments['html_head_link'] ?? [] as $item) {
      $link = $item[0] ?? NULL;
      if (\is_array($link) && ($link['rel'] ?? NULL) === 'modulepreload' && \is_string($link['href'] ?? NULL)) {
        $preloaded[$link['href']] = TRUE;
      }
    }
    foreach ($this->moduleGraph->preloads($modules, $map) as $url) {
      if (!isset($preloaded[$url])) {
        $attachments['html_head_link'][] = [['rel' => 'modulepreload', 'href' => $url]];
      }
    }
  }

  /**
   * Flattens values duplicated by attachment merging (first one wins).
   *
   * @param array<mixed> $import_maps
   *   The merged #attached['import_maps'] of a response or element, or any
   *   map-shaped array.
   *
   * @return array{imports: array<string, string>, scopes: array<string, array<string, string>>}
   *   The import map with one URL per specifier.
   */
  public static function normalize(array $import_maps): array {
    $flatten = static function (array $entries): array {
      $flat = [];
      foreach ($entries as $specifier => $value) {
        $value = \is_array($value) ? reset($value) : $value;
        if (\is_string($value)) {
          $flat[(string) $specifier] = $value;
        }
      }
      return $flat;
    };
    $scopes = [];
    foreach (\is_array($import_maps['scopes'] ?? NULL) ? $import_maps['scopes'] : [] as $scope => $entries) {
      $scopes[(string) $scope] = $flatten(\is_array($entries) ? $entries : []);
    }
    return [
      'imports' => $flatten(\is_array($import_maps['imports'] ?? NULL) ? $import_maps['imports'] : []),
      'scopes' => $scopes,
    ];
  }

}
