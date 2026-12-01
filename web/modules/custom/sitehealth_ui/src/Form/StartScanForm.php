<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Form;

use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Scan\ActiveScanException;
use Drupal\sitehealth_core\Scan\ScanManager;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The "Start scan" button on a project dashboard.
 *
 * FormHooks makes every form on an app route an htmx form, so this one needs no
 * server-side route of its own: its action is the dashboard it sits on. Access
 * is checked when the form is built and again on submit, since a form may be
 * submitted after the account or the membership changed.
 */
final class StartScanForm extends FormBase {

  // FormBase's DependencySerializationTrait needs serializable, non-private
  // properties.
  protected readonly ScanManager $scanManager;

  public function __construct(
    ScanManager $scanManager,
  ) {
    $this->scanManager = $scanManager;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'sitehealth_ui_start_scan';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\sitehealth_core\Entity\Project|null $project
   *   The project of the dashboard.
   *
   * @return array<string, mixed>
   *   The form array.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?Project $project = NULL): array {
    if ($project === NULL) {
      throw new AccessDeniedHttpException();
    }
    self::checkAccess($project);

    $form_state->set('project', $project);
    // The form token is a lazy placeholder with the session context, so the
    // form itself may be cached: without this the token's max-age 0 would make
    // every dashboard uncacheable in Dynamic Page Cache.
    $cache = $form['#cache'] ?? [];
    $cache = is_array($cache) ? $cache : [];
    $cache['max-age'] = Cache::PERMANENT;
    $form['#cache'] = $cache;
    // The default action is the request URI, which after an htmx navigation or
    // a region refresh holds htmx's parameters.
    $form['#action'] = Url::fromRoute('sitehealth_ui.dashboard', ['project' => $project->id()])->toString();
    $form['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Start scan'),
      // Styled by the theme's admin styles (the dashboard's .drupal-admin).
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form array.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $project = $form_state->get('project');
    if (!$project instanceof Project) {
      throw new AccessDeniedHttpException();
    }
    self::checkAccess($project);

    try {
      $this->scanManager->start($project, 'manual', $this->currentUser());
      $this->messenger()->addStatus($this->t('Scan queued.'));
    }
    catch (ActiveScanException) {
      $this->messenger()->addError($this->t('A scan is already active for this project.'));
    }
    $form_state->setRedirect('sitehealth_ui.dashboard', ['project' => $project->id()]);
  }

  /**
   * Only administrators and members with "access sitehealth" may start scans.
   */
  private static function checkAccess(Project $project): void {
    $access = $project->access('scan', NULL, TRUE);
    if (!$access instanceof AccessResultInterface || !$access->isAllowed()) {
      throw new AccessDeniedHttpException();
    }
  }

}
