<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Navigation;

use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Routing\AdminContext;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\sdc_islands\Ssr\DataFetcher;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_ui\Project\ProjectProviderInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Lazy builders for the parts of the shell that depend on the current user.
 *
 * Both callbacks run when the placeholders are replaced, after Dynamic Page
 * Cache stored the page, so the page itself stays cacheable across users. The
 * placeholders (ShellHooks::placeholder()) declare the cache contexts the
 * result varies by and the render cache keeps it per those contexts.
 *
 * Without BigPipe the placeholders are replaced before the response is sent
 * (SingleFlushStrategy), so the islands still carry their server-rendered
 * markup and hydrate as before.
 */
final class ShellBuilder implements TrustedCallbackInterface {

  use StringTranslationTrait;

  /**
   * Name of the cookie shadcn/ui uses for the sidebar: "true" is expanded.
   *
   * Written by js/shell.ts. Read here and by ShellHooks so the first paint has
   * the right width without a layout shift.
   */
  public const SIDEBAR_COOKIE = 'sidebar_state';

  /**
   * Request header js/shell.ts sends when the admin menu slot is filled.
   */
  public const ADMIN_MENU_HEADER = 'X-Sitehealth-Admin-Menu';

  public function __construct(
    private readonly RouteMatchInterface $routeMatch,
    private readonly RequestStack $requestStack,
    private readonly AccountInterface $currentUser,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly MenuBuilder $menus,
    private readonly ProjectProviderInterface $projects,
    private readonly AdminContext $adminContext,
    private readonly DataFetcher $dataFetcher,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['sidebar', 'adminMenu'];
  }

  /**
   * Builds the sidebar island: navigation, project switcher and user menu.
   *
   * The user menu is in the same React root as the navigation (shared sidebar
   * state, the mobile sheet renders both), so the whole island is per user.
   *
   * @return array<mixed>
   *   The render array.
   */
  public function sidebar(): array {
    $request = $this->requestStack->getCurrentRequest();
    $collapsed = $request?->cookies->get(self::SIDEBAR_COOKIE) === 'false';
    $path = (string) parse_url($request?->getRequestUri() ?? '/', PHP_URL_PATH);

    $cacheability = new CacheableMetadata();
    $groups = [];
    $project = $this->menus->items('sitehealth-project', $cacheability);
    if ($project) {
      $groups[] = [
        'id' => 'project',
        'label' => (string) $this->t('Project'),
        'projectScoped' => TRUE,
        'items' => $project,
      ];
    }
    $main = $this->menus->items('sitehealth', $cacheability);
    if ($main) {
      $groups[] = ['id' => 'main', 'label' => '', 'projectScoped' => FALSE, 'items' => $main];
    }

    $projectsUrl = Url::fromRoute('entity.sitehealth_project.collection')->toString();
    // Offered by the project switcher when there is no project yet.
    $createAccess = $this->entityTypeManager->getAccessControlHandler('sitehealth_project')->createAccess(NULL, NULL, [], TRUE);
    assert($createAccess instanceof AccessResultInterface);
    $cacheability->addCacheableDependency($createAccess);
    $siteConfig = $this->configFactory->get('system.site');
    $cacheability = $cacheability
      ->merge(CacheableMetadata::createFromObject($this->projects->getCacheability()))
      ->merge(CacheableMetadata::createFromObject($siteConfig))
      ->addCacheContexts(['user', 'url.path', 'cookies:' . self::SIDEBAR_COOKIE]);

    $sidebar = [
      '#type' => 'component',
      '#component' => 'sitehealth:app-sidebar',
      '#attributes' => ['client:load' => TRUE],
      '#props' => [
        'brand' => 'Sitehealth',
        'collapsed' => $collapsed,
        'currentPath' => $path,
        'homeUrl' => $projectsUrl,
        'projectsBase' => $projectsUrl,
        // The "slug" in the URL is the project's entity ID.
        'projects' => array_map(
          fn (Project $project): array => [
            'slug' => (string) $project->id(),
            'name' => (string) $project->label(),
            // The local copy of the favicon; the project is a cache dependency.
            'icon' => ($uri = $project->getFaviconUri()) === NULL ? NULL : $this->fileUrlGenerator->generateString($uri),
          ],
          $this->projects->getProjects(),
        ),
        // Left out without access: a NULL would not validate as a string.
        ...($createAccess->isAllowed()
          ? ['addProjectUrl' => Url::fromRoute('entity.sitehealth_project.add_form')->toString()]
          : []),
        'groups' => $groups,
        'user' => [
          'name' => $this->currentUser->getDisplayName(),
          'items' => $this->menus->items('account', $cacheability),
        ],
        'labels' => $this->labels(),
      ],
    ];
    $cacheability->applyTo($sidebar);
    return $sidebar;
  }

  /**
   * Builds the admin menu island for the header slot.
   *
   * Empty outside admin routes, without access to system.admin, and when the
   * client already has the menu (header ::ADMIN_MENU_HEADER): the slot keeps
   * its hydrated island across admin pages, so a response with the menu would
   * cost an SSR call and a linkset sub-request just to be discarded.
   *
   * The menu is the core linkset (/system/menu/admin/linkset), access-filtered
   * per user. DataFetcher (sdc_islands) answers it as an internal sub-request
   * in the visitor's session, so the server HTML contains the menu and the
   * island revalidates it in the browser. The sub-response's cacheability and
   * the "user" context DataFetcher adds go into the result.
   *
   * @return array<mixed>
   *   The render array, empty for no menu.
   */
  public function adminMenu(): array {
    $request = $this->requestStack->getCurrentRequest();
    if (!$this->currentUser->isAuthenticated()
      || !$this->adminContext->isAdminRoute($this->routeMatch->getRouteObject())
      || $request?->headers->get(self::ADMIN_MENU_HEADER) === '1') {
      return [];
    }
    $access = Url::fromRoute('system.admin')->access($this->currentUser, TRUE);
    $flags = $this->configFactory->get('system.feature_flags');
    $cacheability = CacheableMetadata::createFromObject($access)
      ->addCacheableDependency($flags)
      ->addCacheContexts(['user.permissions']);
    if (!$access->isAllowed() || !$flags->get('linkset_endpoint')) {
      $empty = [];
      $cacheability->applyTo($empty);
      return $empty;
    }

    $url = Url::fromRoute('system.menu.linkset', ['menu' => 'admin'])->toString();
    $menuCacheability = new CacheableMetadata();
    $fetch = ['url' => $url, 'method' => 'GET', 'accept' => 'application/linkset+json'];
    $response = $this->dataFetcher->fetch([$fetch], $menuCacheability)[$url] ?? NULL;
    $linkset = '';
    if ($response !== NULL && $response['status'] === 200) {
      $linkset = $response['body'];
    }
    else {
      // The island fetches it in the browser; do not keep a page without the
      // server-side menu around for long.
      $menuCacheability->mergeCacheMaxAge(60);
    }
    $cacheability = $cacheability->merge($menuCacheability);

    $menu = [
      '#type' => 'component',
      '#component' => 'sitehealth:admin-menu',
      '#attributes' => ['client:load' => TRUE],
      '#props' => [
        'linkset' => $linkset,
        'linksetUrl' => $url,
        'labels' => [
          'menu' => (string) $this->t('Administration menu'),
          'administration' => (string) $this->t('Administration'),
        ],
      ],
    ];
    $cacheability->applyTo($menu);
    return $menu;
  }

  /**
   * The translated UI strings of the sidebar, as plain strings for the island.
   *
   * Link titles come from the menus (translated there).
   *
   * @return array<string, string>
   *   Strings keyed by their purpose.
   */
  private function labels(): array {
    return [
      'toggleSidebar' => (string) $this->t('Toggle sidebar'),
      'mainNavigation' => (string) $this->t('Main navigation'),
      'navigation' => (string) $this->t('Navigation'),
      'projects' => (string) $this->t('Projects'),
      'switchProject' => (string) $this->t('Switch project'),
      'selectProject' => (string) $this->t('Select project'),
      'allProjects' => (string) $this->t('All projects'),
      'noProjects' => (string) $this->t('No projects'),
      'addProject' => (string) $this->t('Add project'),
      'userMenu' => (string) $this->t('User menu'),
      'darkMode' => (string) $this->t('Dark mode'),
      'close' => (string) $this->t('Close'),
    ];
  }

}
