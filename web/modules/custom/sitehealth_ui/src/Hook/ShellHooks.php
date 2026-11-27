<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Hook;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\AdminContext;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\sitehealth_ui\Navigation\ShellBuilder;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Prepares the app shell variables for the theme's page template.
 *
 * Everything in here is the same for every user on a route: the user-specific
 * parts (sidebar with the user menu, admin menu) are lazy builders of
 * ShellBuilder, so Dynamic Page Cache can serve the page.
 */
final class ShellHooks {

  use StringTranslationTrait;

  public function __construct(
    private readonly RouteMatchInterface $routeMatch,
    private readonly RequestStack $requestStack,
    private readonly AccountInterface $currentUser,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly AdminContext $adminContext,
  ) {}

  /**
   * Adds the shell library and settings on shell pages.
   *
   * @param array<mixed> $attachments
   *   The page attachments.
   */
  #[Hook('page_attachments')]
  public function pageAttachments(array &$attachments): void {
    $siteConfig = $this->configFactory->get('system.site');
    $metadata = BubbleableMetadata::createFromRenderArray($attachments)
      ->merge(BubbleableMetadata::createFromObject($this->baseCacheability()))
      ->merge(BubbleableMetadata::createFromObject($siteConfig));
    if ($this->mode() !== NULL) {
      $siteName = $siteConfig->get('name');
      // The title of a main-content-only response (htmx) lacks the site name
      // part of the full page title.
      $metadata = $metadata->merge((new BubbleableMetadata())->setAttachments([
        'library' => ['sitehealth_ui/shell'],
        'drupalSettings' => ['sitehealthUi' => ['titleSuffix' => ' | ' . (is_string($siteName) ? $siteName : '')]],
      ]));
    }
    $metadata->applyTo($attachments);
  }

  /**
   * Adds `sitehealth_shell` to the page variables of app routes.
   *
   * The theme's page.html.twig renders the shell when the variable is set and
   * its plain layout otherwise. App routes (option `_sitehealth_ui_app`) and
   * administrative routes (`_admin_route`, i.e. /admin/*) get the shell. On app
   * routes the page title block is removed: the page content brings its own
   * <h1>, which an htmx response (main content only) has to contain as well.
   * Admin controllers print no <h1> themselves, so there the page title block
   * stays, and so do the local tasks and actions blocks the theme places in
   * the content region.
   *
   * @param array{page?: array<string, mixed>} $variables
   *   The page template variables.
   */
  #[Hook('preprocess_page')]
  public function preprocessPage(array &$variables): void {
    // What the template structure depends on goes onto the content element,
    // which is rendered (and bubbles) in both layouts.
    $page = $variables['page'] ?? [];
    $cacheability = $this->baseCacheability()->addCacheContexts(['cookies:' . ShellBuilder::SIDEBAR_COOKIE]);
    if (is_array($page['content'] ?? NULL)) {
      $cacheability->applyTo($page['content']);
      $variables['page'] = $page;
    }

    $mode = $this->mode();
    if ($mode === NULL) {
      return;
    }
    $isApp = $mode === 'app';
    $collapsed = $this->requestStack->getCurrentRequest()?->cookies->get(ShellBuilder::SIDEBAR_COOKIE) === 'false';

    $variables['sitehealth_shell'] = [
      'state' => $collapsed ? 'collapsed' : 'expanded',
      // Lazy builders: what depends on the user is rendered when the
      // placeholders are replaced, and render-cached per these contexts. The
      // contexts of a placeholder do not bubble into the page's cache entry.
      'sidebar' => [
        '#lazy_builder' => ['sitehealth_ui.shell_builder:sidebar', []],
        '#create_placeholder' => TRUE,
        '#cache' => [
          'keys' => ['sitehealth_ui', 'sidebar'],
          'contexts' => ['user', 'url.path', 'route', 'cookies:sidebar_state', 'languages:language_interface'],
        ],
      ],
      'admin_menu' => $isApp ? NULL : [
        '#lazy_builder' => ['sitehealth_ui.shell_builder:adminMenu', []],
        '#create_placeholder' => TRUE,
        '#cache' => [
          'keys' => ['sitehealth_ui', 'adminMenu'],
          'contexts' => ['user', 'route', 'headers:X-Sitehealth-Admin-Menu', 'languages:language_interface'],
        ],
      ],
      'admin' => !$isApp,
      'messages' => ['#type' => 'status_messages'],
      // Shows the messages as toasts. The same for every user.
      'toaster' => [
        '#type' => 'component',
        '#component' => 'sitehealth:toaster',
        '#attributes' => ['client:load' => TRUE],
        '#props' => [
          'labels' => [
            'notifications' => (string) $this->t('Notifications'),
            'close' => (string) $this->t('Close notification'),
          ],
        ],
        '#cache' => [
          'keys' => ['sitehealth_ui', 'toaster'],
          'contexts' => ['languages:language_interface'],
        ],
      ],
      'labels' => ['toggleSidebar' => (string) $this->t('Toggle sidebar')],
    ];

    if ($isApp && is_array($page['content'] ?? NULL)) {
      foreach ($page['content'] as $key => $element) {
        if (is_array($element) && ($element['#plugin_id'] ?? NULL) === 'page_title_block') {
          unset($page['content'][$key]);
        }
      }
      $variables['page'] = $page;
    }
  }

  /**
   * Whether this request renders the shell, and for what kind of route.
   *
   * @return 'app'|'admin'|null
   *   NULL for the plain layout: not an app or admin route, or anonymous.
   */
  private function mode(): ?string {
    $route = $this->routeMatch->getRouteObject();
    if (!$this->currentUser->isAuthenticated()) {
      return NULL;
    }
    if ($route?->getOption('_sitehealth_ui_app')) {
      return 'app';
    }
    return $this->adminContext->isAdminRoute($route) ? 'admin' : NULL;
  }

  /**
   * What the decision of ::mode() depends on.
   */
  private function baseCacheability(): CacheableMetadata {
    return (new CacheableMetadata())->addCacheContexts(['route', 'user.roles:authenticated']);
  }

}
