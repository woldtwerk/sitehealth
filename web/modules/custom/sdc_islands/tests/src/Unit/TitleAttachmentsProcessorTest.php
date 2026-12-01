<?php

declare(strict_types=1);

namespace Drupal\Tests\sdc_islands\Unit;

use Drupal\Core\Render\AttachmentsInterface;
use Drupal\Core\Render\AttachmentsResponseProcessorInterface;
use Drupal\Core\Render\HtmlResponse;
use Drupal\Tests\UnitTestCase;
use Drupal\sdc_islands\Render\TitleAttachmentsProcessor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the page title set by an opted-in island.
 *
 * Catches an island title that is not escaped, the first instead of the
 * last island in the document winning (html_head lists them in reverse
 * document order, see RenderContext::bubble()), a title of an island in a
 * placeholder (attached while the inner processor renders it) being missed or
 * beating the page's own, a <title> in the body being replaced, and responses
 * without a head or a head <title> being changed.
 */
#[CoversClass(TitleAttachmentsProcessor::class)]
#[Group('sdc_islands')]
final class TitleAttachmentsProcessorTest extends UnitTestCase {

  /**
   * The last island title replaces the head title, escaped; only on pages.
   */
  public function testLastTitleWinsOnFullPagesOnly(): void {
    // The inner processor renders placeholders: their islands' attachments
    // only show up in the final attachments.
    $inner = new class implements AttachmentsResponseProcessorInterface {

      /**
       * {@inheritdoc}
       */
      public function processAttachments(AttachmentsInterface $response) {
        $attachments = $response->getAttachments();
        unset($attachments['html_response_attachment_placeholders']);
        $attachments['html_head'][] = TitleAttachmentsProcessor::attachment('<b>Placeholder</b> & co');
        $response->setAttachments($attachments);
        return $response;
      }

    };
    $processor = new TitleAttachmentsProcessor($inner);
    $html = '<html><head><title>Site | Page</title></head><body><svg><title>Icon</title></svg></body></html>';

    // Islands bubble in reverse document order: the last one comes first.
    $page = new HtmlResponse($html);
    $page->setAttachments([
      'html_response_attachment_placeholders' => ['head' => '<head-placeholder>'],
      'html_head' => [TitleAttachmentsProcessor::attachment('Last'), TitleAttachmentsProcessor::attachment('First')],
    ]);
    $processor->processAttachments($page);
    $this->assertSame(
      '<html><head><title>Last</title></head><body><svg><title>Icon</title></svg></body></html>',
      $page->getContent()
    );

    // Without an island title of its own, the page takes the placeholder's.
    $page = new HtmlResponse($html);
    $page->setAttachments(['html_response_attachment_placeholders' => ['head' => '<head-placeholder>']]);
    $processor->processAttachments($page);
    $this->assertSame(
      '<html><head><title>&lt;b&gt;Placeholder&lt;/b&gt; &amp; co</title></head><body>'
      . '<svg><title>Icon</title></svg></body></html>',
      $page->getContent()
    );

    // A response without a head placeholder (htmx fragment, BigPipe
    // replacement) or without a <title> in its head stays as it is.
    $fragment = new HtmlResponse($html);
    $fragment->setAttachments(['html_head' => [TitleAttachmentsProcessor::attachment('First')]]);
    $processor->processAttachments($fragment);
    $this->assertSame($html, $fragment->getContent());
    $untitled = '<html><head></head><body><svg><title>Icon</title></svg></body></html>';
    $page = new HtmlResponse($untitled);
    $page->setAttachments(['html_response_attachment_placeholders' => ['head' => '<head-placeholder>']]);
    $processor->processAttachments($page);
    $this->assertSame($untitled, $page->getContent());
  }

}
