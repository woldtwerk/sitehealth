<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Render;

use Drupal\Component\Utility\Html;
use Drupal\Core\Render\AttachmentsInterface;
use Drupal\Core\Render\AttachmentsResponseProcessorInterface;
use Drupal\Core\Render\HtmlResponse;

/**
 * Sets the page <title> from an island that opted in.
 *
 * Islands of components with thirdPartySettings.sdc_islands.title: true in
 * their component.yml attach their server-rendered title with
 * ::attachment(). The page title is printed by the theme's html.html.twig
 * (metatag fills head_title in preprocess), so this decorator replaces the
 * text of the first <title> in the head of a full HTML response, after
 * everything else processed it. The last island title in the document wins;
 * it is escaped.
 *
 * That is the FIRST title item in html_head: the renderer bubbles a rendered
 * element's attachments in front of those of its earlier siblings
 * (RenderContext::bubble() merges the current frame into its parent, current
 * first), so html_head lists islands in reverse document order. Render cache
 * hits bubble the same way. Placeholders are rendered by the inner processor
 * and their attachments are appended after the page's, so an island title
 * from a placeholder only counts when no island outside placeholders set one.
 *
 * The title travels as an html_head item that renders nothing, under the key
 * self::KEY, not as an attachment type of its own: core renders the response's
 * placeholders inside its own processor and only then refuses unknown
 * attachment types, so a custom type bubbling from an island in a placeholder
 * would throw after any decorator removed it. As an html_head item it is
 * allowed everywhere, and the final attachments this decorator reads after
 * delegating include the islands of placeholders. Responses without a head
 * placeholder (htmx fragments such as sdc_islands_defer's, BigPipe
 * replacements) are left alone; their island titles are lost. An htmx
 * fragment still prints the route title in its own <title>, which its swap
 * ignores (ignoreTitle:true, core's Htmx::swap() default).
 *
 * Decoration priority: it only acts after the inner processors returned, so
 * it must be outside core's processor and BigPipe's (priority 0), which render
 * placeholders. It is independent of the import map decorators (importmap
 * polyfill -300, AttachedImportMapProcessor -200): each handles only its own
 * attachments. See sdc_islands.services.yml.
 */
final class TitleAttachmentsProcessor implements AttachmentsResponseProcessorInterface {

  /**
   * The html_head key of an island title.
   */
  public const KEY = 'sdc_islands_title';

  public function __construct(
    private readonly AttachmentsResponseProcessorInterface $inner,
  ) {}

  /**
   * The html_head item that carries an island's title.
   *
   * @param string $title
   *   The title text, unescaped.
   *
   * @return array{0: array<string, mixed>, 1: string}
   *   An html_head item that prints nothing.
   */
  public static function attachment(string $title): array {
    return [
      ['#type' => 'inline_template', '#template' => '', '#sdc_islands_title' => $title],
      self::KEY,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function processAttachments(AttachmentsInterface $response) {
    $placeholders = $response->getAttachments()['html_response_attachment_placeholders'] ?? NULL;
    $full_page = $response instanceof HtmlResponse && \is_array($placeholders) && !empty($placeholders['head']);
    $response = $this->inner->processAttachments($response);
    if (!$full_page || !$response instanceof HtmlResponse) {
      return $response;
    }
    $title = NULL;
    $head = $response->getAttachments()['html_head'] ?? [];
    foreach (\is_array($head) ? $head : [] as $item) {
      $element = \is_array($item) && ($item[1] ?? NULL) === self::KEY ? $item[0] ?? NULL : NULL;
      if (\is_array($element) && \is_string($element['#sdc_islands_title'] ?? NULL)) {
        $title = $element['#sdc_islands_title'];
        break;
      }
    }
    $content = $response->getContent();
    if ($title === NULL || !\is_string($content)) {
      return $response;
    }
    $head_end = stripos($content, '</head>');
    $head_html = $head_end === FALSE ? $content : substr($content, 0, $head_end);
    $replaced = preg_replace_callback(
      '@(<title\b[^>]*>).*?(</title>)@is',
      static fn(array $match): string => $match[1] . Html::escape($title) . $match[2],
      $head_html,
      1,
      $count
    );
    if ($count === 1 && \is_string($replaced)) {
      $response->setContent($replaced . ($head_end === FALSE ? '' : substr($content, $head_end)));
    }
    return $response;
  }

}
