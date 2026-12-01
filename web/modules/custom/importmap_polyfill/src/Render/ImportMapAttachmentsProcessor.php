<?php

declare(strict_types=1);

namespace Drupal\importmap_polyfill\Render;

use Drupal\Core\Asset\AttachedAssets;
use Drupal\Core\Render\AttachmentsInterface;
use Drupal\Core\Render\AttachmentsResponseProcessorInterface;
use Drupal\importmap_polyfill\ImportMapRenderer;
use Drupal\importmap_polyfill\ImportMapResolver;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Emits the import map and module preloads at the start of the HTML head.
 *
 * Mirrors the change of core MR !16912 to HtmlResponseAttachmentsProcessor:
 * the map comes first, because a browser ignores an import map that follows a
 * module script or module preload, then the preloads of the attached
 * libraries. Only a document with a head placeholder gets them: core renders
 * #attached['html_head'] only into that placeholder, and responses that are
 * merged into an existing page (HtmxRenderer, BigPipe replacements) have none,
 * since a page supports a single, unchangeable import map.
 *
 * The elements are prepended to #attached['html_head'] under core's keys
 * ('importmap', 'modulepreload:PATH'), so inner decorators can find the map.
 * The MR's module preloads for Ajax and htmx responses are not polyfilled.
 */
final class ImportMapAttachmentsProcessor implements AttachmentsResponseProcessorInterface {

  public function __construct(
    private readonly AttachmentsResponseProcessorInterface $inner,
    private readonly ImportMapResolver $resolver,
    private readonly ImportMapRenderer $renderer,
    private readonly RequestStack $requestStack,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function processAttachments(AttachmentsInterface $response) {
    /** @var array{html_response_attachment_placeholders?: array<string, mixed>, html_head?: list<array{0: array<string, mixed>, 1: string}>} $attachments */
    $attachments = $response->getAttachments();
    if (!empty($attachments['html_response_attachment_placeholders']['head'])) {
      $assets = AttachedAssets::createFromRenderArray(['#attached' => $attachments]);
      // Like core: libraries the client reports as loaded are not preloaded.
      $ajax_page_state = $this->requestStack->getCurrentRequest()?->attributes->get('ajax_page_state');
      $loaded = \is_array($ajax_page_state) && \is_string($ajax_page_state['libraries'] ?? NULL)
        ? $ajax_page_state['libraries']
        : '';
      $assets->setAlreadyLoadedLibraries($loaded === '' ? [] : explode(',', $loaded));

      $head = $this->renderer->render($this->resolver->getImportMap())
        + $this->renderer->renderModulePreloads($this->resolver->getModulePreloads($assets));
      if ($head) {
        $html_head = [];
        foreach ($head as $key => $element) {
          $html_head[] = [$element, $key];
        }
        $attachments['html_head'] = array_merge($html_head, $attachments['html_head'] ?? []);
        $response->setAttachments($attachments);
      }
    }
    return $this->inner->processAttachments($response);
  }

}
