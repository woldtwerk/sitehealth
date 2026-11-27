<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Hook;

use Drupal\Component\Utility\Html;
use Drupal\Core\Controller\TitleResolverInterface;
use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\Render\Element;
use Drupal\Core\Render\ElementInfoManagerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\sitehealth_ui\Form\FormIslandProps;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Forms on app routes: they submit through htmx and render in the shell.
 *
 * Forms of `_sitehealth_ui_app` routes (and only those: admin forms keep their
 * normal POST) get `hx-post`, `hx-target="#main"` and the same swap as the
 * shell's boosted links; the response is main-content-only because shell.ts
 * adds `_wrapper_format=drupal_htmx` to every request that targets #main. A
 * form with validation errors comes back as the re-rendered form (with its
 * messages) into #main, a redirect is converted by HtmxRedirectSubscriber.
 *
 * The attributes are set in a `#pre_render` callback, not in the alter: file
 * elements add `enctype=multipart/form-data` and `#ajax` elements are
 * processed while the form is built, after `hook_form_alter()`. A form is
 * left on its normal POST when it
 *
 * - has a file or managed_file element or a multipart `enctype` (htmx would
 *   need `hx-encoding`, and Drupal's upload widgets use Ajax anyway),
 * - has an element with `#ajax` (Drupal's Ajax framework already submits and
 *   rebuilds it; two submit mechanisms must not run on one form),
 * - does not post to a path of this site (`#method` other than post, or a
 *   `#action` that is not a local path),
 * - or sets `$form['#sitehealth_ui_htmx'] = FALSE`.
 *
 * A form that starts a batch needs no check here: its submit handler makes a
 * redirect to /batch, which HtmxRedirectSubscriber sends as `HX-Redirect`
 * (a normal navigation).
 *
 * The Project entity forms also get a heading (the page title block is not
 * rendered on app routes), the admin form styling, and after saving a message
 * and a redirect to the project dashboard. Deleting redirects to the project
 * list (core's delete form, through the entity's `collection` link).
 */
final class FormHooks implements TrustedCallbackInterface {

  use StringTranslationTrait;

  public function __construct(
    private readonly RouteMatchInterface $routeMatch,
    private readonly RequestStack $requestStack,
    private readonly TitleResolverInterface $titleResolver,
    private readonly ElementInfoManagerInterface $elementInfo,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['afterBuild', 'afterSave', 'enableRedirect', 'renderIsland'];
  }

  /**
   * Implements hook_form_alter().
   *
   * @param array<mixed> $form
   *   The form.
   */
  #[Hook('form_alter')]
  public function formAlter(array &$form, FormStateInterface $form_state, string $form_id): void {
    if (!$this->routeMatch->getRouteObject()?->getOption('_sitehealth_ui_app')) {
      return;
    }
    // The element's defaults are added after the alter hooks and only where
    // the key is unset: keep the form's own callbacks (a `#pre_render` would
    // have to include preRenderForm(), which writes method and action).
    $afterBuild = $form['#after_build'] ?? $this->elementInfo->getInfoProperty('form', '#after_build', []);
    $form['#after_build'] = [...(is_array($afterBuild) ? $afterBuild : []), [self::class, 'afterBuild']];

    self::addRedirectHandler($form);

    $formObject = $form_state->getFormObject();
    if (!$formObject instanceof ContentEntityForm || $formObject->getEntity()->getEntityTypeId() !== 'sitehealth_project') {
      return;
    }
    $attributes = is_array($form['#attributes'] ?? NULL) ? $form['#attributes'] : [];
    $classes = is_array($attributes['class'] ?? NULL) ? $attributes['class'] : [];
    $attributes['class'] = [...$classes, 'drupal-admin'];
    $form['#attributes'] = $attributes;
    $form['sitehealth_header'] = ['#weight' => -100] + $this->header($formObject);
    $saves = in_array($formObject->getOperation(), ['add', 'edit'], TRUE);
    if ($saves) {
      // The island renders the form from its processed elements (props).
      $preRender = is_array($form['#pre_render'] ?? NULL) ? $form['#pre_render'] : [];
      $form['#pre_render'] = [...$preRender, [self::class, 'renderIsland']];
    }
    // The delete form (a confirm form) redirects to the list by itself.
    $actions = $form['actions'] ?? NULL;
    if ($saves && is_array($actions) && is_array($actions['submit'] ?? NULL)) {
      $submit = is_array($actions['submit']['#submit'] ?? NULL) ? $actions['submit']['#submit'] : [];
      $actions['submit']['#submit'] = [...$submit, [self::class, 'afterSave']];
      $form['actions'] = $actions;
    }
  }

  /**
   * Adds ::enableRedirect() to the form and to every element with handlers.
   *
   * Added last: the submit handlers of a button replace the form's, and the
   * redirect is read after all of them ran. Elements added to the form later
   * (a handler of the entity form adds its own button) are not reached; the
   * form-level handler covers buttons without handlers of their own.
   *
   * @param array<mixed> $element
   *   The form or an element of it.
   */
  private static function addRedirectHandler(array &$element): void {
    if (isset($element['#submit']) && is_array($element['#submit'])) {
      $element['#submit'][] = [self::class, 'enableRedirect'];
    }
    foreach ($element as $key => $child) {
      if (is_string($key) && !str_starts_with($key, '#') && is_array($child)) {
        self::addRedirectHandler($child);
        $element[$key] = $child;
      }
    }
  }

  /**
   * Builds the heading of a project form: breadcrumb and <h1>.
   *
   * @return array<string, mixed>
   *   The page header component.
   */
  private function header(EntityFormInterface $formObject): array {
    $route = $this->routeMatch->getRouteObject();
    $request = $this->requestStack->getCurrentRequest();
    $title = $route !== NULL && $request !== NULL ? $this->titleResolver->getTitle($request, $route) : '';
    // The title may be markup with a placeholder (<em>); the component escapes.
    $title = Html::decodeEntities(strip_tags((string) (is_array($title) ? '' : $title)));

    $breadcrumbs = [[
      'label' => (string) $this->t('Projects'),
      'url' => Url::fromRoute('entity.sitehealth_project.collection')->toString(),
    ],
    ];
    $entity = $formObject->getEntity();
    if (!$entity->isNew()) {
      $breadcrumbs[] = [
        'label' => (string) $entity->label(),
        'url' => Url::fromRoute('sitehealth_ui.dashboard', ['project' => $entity->id()])->toString(),
      ];
    }
    $breadcrumbs[] = ['label' => $title];

    return [
      '#type' => 'component',
      '#component' => 'sitehealth:page-header',
      '#props' => [
        'title' => $title,
        'breadcrumbs' => $breadcrumbs,
        'breadcrumb_label' => (string) $this->t('Breadcrumb'),
      ],
    ];
  }

  /**
   * Submit handler: status message and redirect to the project dashboard.
   *
   * @param array<mixed> $form
   *   The form.
   */
  public static function afterSave(array &$form, FormStateInterface $form_state): void {
    $formObject = $form_state->getFormObject();
    if (!$formObject instanceof EntityFormInterface) {
      return;
    }
    $entity = $formObject->getEntity();
    $args = ['%label' => (string) $entity->label()];
    \Drupal::messenger()->addStatus($formObject->getOperation() === 'add'
      ? new TranslatableMarkup('Created project %label.', $args)
      : new TranslatableMarkup('Saved project %label.', $args));
    $form_state->setRedirect('sitehealth_ui.dashboard', ['project' => $entity->id()]);
  }

  /**
   * After-build callback of the form: makes it an htmx form if it may be.
   *
   * Runs once the form is processed, so file elements (multipart `enctype`) and
   * `#ajax` elements are known.
   *
   * @param array<mixed> $form
   *   The form element, processed.
   *
   * @return array<mixed>
   *   The form element.
   */
  public static function afterBuild(array $form, FormStateInterface $form_state): array {
    $action = $form['#action'] ?? NULL;
    $attributes = is_array($form['#attributes'] ?? NULL) ? $form['#attributes'] : [];
    $method = $form['#method'] ?? 'post';
    if (($form['#sitehealth_ui_htmx'] ?? TRUE) === FALSE
      || !is_string($method) || strtolower($method) !== 'post'
      || !is_string($action) || !self::isLocalAction($action)
      || ($attributes['enctype'] ?? '') === 'multipart/form-data'
      || self::hasAjaxOrFile($form)) {
      return $form;
    }
    $form['#attributes'] = [
      'hx-post' => $action,
      'hx-target' => '#main',
      // The swap of the shell's boosted links (page.html.twig, NavLink).
      'hx-swap' => 'innerHTML transition:true',
    ] + $attributes;
    // Core's FormBuilder adds an out-of-band swap of the new form_build_id
    // input when the target is not a whole form. #main replaces the form, so
    // htmx would pull that input out of the response and the swapped form
    // would have none.
    $buildId = $form['form_build_id'] ?? NULL;
    if (is_array($buildId) && is_array($buildId['#attributes'] ?? NULL)) {
      unset($buildId['#attributes']['data-hx-swap-oob'], $buildId['#attributes']['hx-swap-oob']);
      $form['form_build_id'] = $buildId;
    }
    return $form;
  }

  /**
   * Pre-render callback of add and edit: the island replaces the form markup.
   *
   * Runs after the errors of a failed submit were set on the elements, so the
   * props carry them and the user's input. The page header, `#cache` and
   * `#attached` (the form action placeholder) are kept.
   *
   * @param array<mixed> $form
   *   The form, processed.
   *
   * @return array<mixed>
   *   The header and the island.
   */
  public static function renderIsland(array $form): array {
    // The island's delete link is a plain link: core's dialog library, which
    // the element attaches, is not needed.
    $actions = $form['actions'] ?? NULL;
    if (is_array($actions) && is_array($actions['delete'] ?? NULL)) {
      unset($actions['delete']['#attached']);
      $form['actions'] = $actions;
    }
    $build = [
      '#type' => 'container',
      'header' => $form['sitehealth_header'] ?? [],
      'island' => [
        '#type' => 'component',
        '#component' => 'sitehealth:entity-form',
        '#props' => FormIslandProps::fromForm($form),
        '#attributes' => ['client:load' => TRUE],
      ],
    ];
    // The form token is a lazy builder placeholder attached to its element,
    // which is not rendered: bubble what all elements carry to the island.
    self::collectMetadata($form, BubbleableMetadata::createFromRenderArray($form))->applyTo($build);
    return $build;
  }

  /**
   * Merges the #cache and #attached of all descendants into the metadata.
   *
   * @param array<mixed> $element
   *   The element.
   * @param \Drupal\Core\Render\BubbleableMetadata $metadata
   *   The metadata collected so far.
   *
   * @return \Drupal\Core\Render\BubbleableMetadata
   *   The merged metadata (merge() returns a new object).
   */
  private static function collectMetadata(array $element, BubbleableMetadata $metadata): BubbleableMetadata {
    foreach ($element as $key => $child) {
      if (is_string($key) && !Element::property($key) && is_array($child)) {
        $metadata = self::collectMetadata($child, $metadata->merge(BubbleableMetadata::createFromRenderArray($child)));
      }
    }
    return $metadata;
  }

  /**
   * Last submit handler of an htmx form: lets the form redirect.
   *
   * Core disables every form redirect for a request with the HX-Request
   * header: the form is rebuilt instead. A redirect is what we want (it becomes
   * HX-Location, HtmxRedirectSubscriber), so this handler, added to the form
   * and to every button with its own handlers in formAlter(), enables it again.
   * Handlers run before the redirect is read. Forms that did not become htmx
   * forms (afterBuild()) are left alone.
   *
   * @param array<mixed> $form
   *   The form.
   */
  public static function enableRedirect(array &$form, FormStateInterface $form_state): void {
    $attributes = $form['#attributes'] ?? NULL;
    if (is_array($attributes) && isset($attributes['hx-post'])) {
      $form_state->disableRedirect(FALSE);
    }
  }

  /**
   * Tells whether the form action posts to a path of this site.
   *
   * FormBuilder leaves a placeholder for the action (it is replaced when the
   * response is sent; the form cache must not hold the request URI); the
   * action is the URI of the current request. Its value cannot be read here,
   * but the placeholder can be used as the value of `hx-post` and is replaced
   * together with the one in `action`.
   */
  private static function isLocalAction(string $action): bool {
    return str_starts_with($action, 'form_action_p_')
      || (str_starts_with($action, '/') && !str_starts_with($action, '//'));
  }

  /**
   * Tells whether an element or a descendant uploads a file or uses Ajax.
   *
   * @param array<mixed> $element
   *   The element.
   */
  private static function hasAjaxOrFile(array $element): bool {
    if (isset($element['#ajax']) || in_array($element['#type'] ?? NULL, ['file', 'managed_file'], TRUE)) {
      return TRUE;
    }
    foreach ($element as $key => $child) {
      if (is_string($key) && !str_starts_with($key, '#') && is_array($child) && self::hasAjaxOrFile($child)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
