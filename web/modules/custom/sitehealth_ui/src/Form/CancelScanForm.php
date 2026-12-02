<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Form;

use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Entity\ScanRun;
use Drupal\sitehealth_core\Scan\ScanManager;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The "Cancel scan" button on a project dashboard.
 *
 * Like StartScanForm, FormHooks makes this an htmx form with the dashboard as
 * its action, so it needs no route of its own. Access and the run's project
 * are checked when the form is built and again on submit, since a form may be
 * submitted after the account, the membership or the run changed.
 */
final class CancelScanForm extends FormBase {

  // FormBase's DependencySerializationTrait needs serializable, non-private
  // properties.
  protected readonly ScanManager $scanManager;
  protected readonly EntityTypeManagerInterface $entityTypeManager;

  public function __construct(
    ScanManager $scanManager,
    EntityTypeManagerInterface $entityTypeManager,
  ) {
    $this->scanManager = $scanManager;
    $this->entityTypeManager = $entityTypeManager;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'sitehealth_ui_cancel_scan';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\sitehealth_core\Entity\Project|null $project
   *   The project of the dashboard.
   * @param int|null $run_id
   *   The ID of the run to cancel.
   *
   * @return array<string, mixed>
   *   The form array.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?Project $project = NULL, ?int $run_id = NULL): array {
    if ($project === NULL || $run_id === NULL) {
      throw new AccessDeniedHttpException();
    }
    self::checkAccess($project);
    if ($this->loadRun($project, $run_id) === NULL) {
      throw new AccessDeniedHttpException();
    }

    $form_state->set('project', $project);
    $form_state->set('run_id', $run_id);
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
      '#value' => $this->t('Cancel scan'),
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
    $run_id = $form_state->get('run_id');
    $run = is_numeric($run_id) ? $this->loadRun($project, (int) $run_id) : NULL;
    if ($run === NULL) {
      throw new AccessDeniedHttpException();
    }

    if (in_array($run->get('status')->getString(), ['queued', 'running'], TRUE)) {
      $this->scanManager->cancel($run);
      $this->messenger()->addStatus($this->t('Scan cancelled.'));
    }
    else {
      $this->messenger()->addStatus($this->t('The scan is no longer active.'));
    }
    $form_state->setRedirect('sitehealth_ui.dashboard', ['project' => $project->id()]);
  }

  /**
   * Loads the run, if it belongs to the project.
   */
  private function loadRun(Project $project, int $run_id): ?ScanRun {
    $run = $this->entityTypeManager->getStorage('sitehealth_scan_run')->load($run_id);
    if (!$run instanceof ScanRun || (int) $run->get('project')->getString() !== (int) $project->id()) {
      return NULL;
    }
    return $run;
  }

  /**
   * Only administrators and members with "access sitehealth" may cancel scans.
   */
  private static function checkAccess(Project $project): void {
    $access = $project->access('scan', NULL, TRUE);
    if (!$access instanceof AccessResultInterface || !$access->isAllowed()) {
      throw new AccessDeniedHttpException();
    }
  }

}
