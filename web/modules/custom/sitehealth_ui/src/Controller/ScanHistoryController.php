<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Controller;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Url;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Entity\ScanRun;
use Drupal\sitehealth_core\Scan\ScanRepository;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The scan history of a project.
 *
 * Every run, newest first, with the delta of each score to the previous
 * completed run. The delta is text with a sign, never colour alone. The page
 * title is the route's title (AppPageController::title()), so the controller
 * sets no #title: it would override the callback.
 */
final class ScanHistoryController extends ControllerBase {

  use AutowireTrait;
  use PageHeaderTrait;

  /**
   * The rows of one history page.
   */
  private const PAGE_SIZE = 25;

  /**
   * The score keys, in display order.
   */
  private const METRICS = ['performance', 'accessibility', 'best_practices', 'seo'];

  public function __construct(
    private readonly ScanRepository $scanRepository,
    private readonly DateFormatterInterface $dateFormatter,
    private readonly EntityFieldManagerInterface $fieldManager,
  ) {}

  /**
   * The scan runs of a project, newest first.
   *
   * A page number past the end of the history has no rows, and core's pager
   * renders nothing for a single page: such a request is redirected to the
   * last page instead of showing an empty history. A page number that is not
   * a non-negative integer, or too large for any history, is invalid to the
   * pager's query and is redirected to the history without a page number.
   *
   * @param \Drupal\sitehealth_core\Entity\Project $project
   *   The project (upcast from the route).
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request, for the page number.
   *
   * @return array<string, mixed>|\Symfony\Component\HttpFoundation\RedirectResponse
   *   A render array, or the redirect to the last page of the history.
   */
  public function scans(Project $project, Request $request): array|RedirectResponse {
    // The pager's query would offset by a negative or non-numeric page number
    // and the database rejects it before the redirect below can run. Nine
    // digits bound the page: that large is out of range for any history, and
    // the bound keeps the offset inside an integer.
    $page = $request->query->all()['page'] ?? NULL;
    if ($page !== NULL && (!is_string($page) || preg_match('/^\d{1,9}$/', $page) !== 1)) {
      return new RedirectResponse(Url::fromRoute('sitehealth_ui.scans', [
        'project' => $project->id(),
      ])->toString());
    }

    // Saving a run invalidates the list tag; the shown runs are dependencies
    // of their own, and so are the accounts that started them.
    $cacheability = CacheableMetadata::createFromObject($project)
      ->addCacheTags(['sitehealth_scan_run_list'])
      ->addCacheContexts([
        'languages:language_interface',
        'timezone',
        'route',
        'url.query_args.pagers:0',
      ]);

    $history = $this->scanRepository->runHistory($project, self::PAGE_SIZE);

    // One loadMultiple() for the triggerers: no query per row.
    $uids = [];
    foreach ($history as $entry) {
      $uid = (int) $entry['run']->get('triggered_by')->getString();
      if ($uid > 0) {
        $uids[$uid] = $uid;
      }
    }
    $accounts = $uids === [] ? [] : $this->entityTypeManager()->getStorage('user')->loadMultiple($uids);

    $rows = [];
    foreach ($history as $entry) {
      $run = $entry['run'];
      $cacheability->addCacheableDependency($run);
      $account = $accounts[(int) $run->get('triggered_by')->getString()] ?? NULL;
      if ($account instanceof UserInterface) {
        $cacheability->addCacheableDependency($account);
      }
      // A completed run, or a failed one whose audits observed pages, has
      // aggregates: same rule as the dashboard.
      $aggregates = $run->get('status')->getString() === 'completed'
        || ($run->get('status')->getString() === 'failed'
          && (int) $run->get('pages_ok')->getString() + (int) $run->get('pages_failed')->getString() > 0);
      $scores = [];
      foreach (self::METRICS as $key) {
        $value = $run->get('score_' . $key)->getString();
        $scores[$key] = [
          'value' => $aggregates ? ($value === '' ? '—' : $value) : '—',
          'delta' => $aggregates && $entry['previous'] !== NULL
            ? $this->delta($value, $entry['previous'][$key] ?? NULL)
            : NULL,
        ];
      }
      $rows[] = [
        'created' => $this->date($run, 'created'),
        'status' => $this->fieldLabel($run, 'status'),
        'error' => $run->get('status')->getString() === 'failed' ? $run->get('error')->getString() : '',
        'trigger' => $this->fieldLabel($run, 'trigger'),
        'triggered_by' => $account?->getDisplayName(),
        'aggregates' => $aggregates,
        'pages_ok' => $aggregates ? (string) (int) $run->get('pages_ok')->getString() : '—',
        'pages_failed' => $aggregates ? (string) (int) $run->get('pages_failed')->getString() : '—',
        'scores' => $scores,
        'issues_open' => $aggregates ? (string) (int) $run->get('issues_open')->getString() : '—',
        'issues_new' => $aggregates ? (string) (int) $run->get('issues_new')->getString() : '—',
        'issues_fixed' => $aggregates ? (string) (int) $run->get('issues_fixed')->getString() : '—',
      ];
    }

    $pager = NULL;
    $empty = NULL;
    if ($rows === []) {
      $count = $this->scanRepository->runCount($project);
      if ($count > 0) {
        $last = max(0, (int) ceil($count / self::PAGE_SIZE) - 1);
        return new RedirectResponse(Url::fromRoute('sitehealth_ui.scans', [
          'project' => $project->id(),
        ], $last > 0 ? ['query' => ['page' => $last]] : [])->toString());
      }
      $empty = (string) $this->t('No scan runs yet.');
    }
    else {
      $pager = ['#type' => 'pager'];
    }

    // The column titles are the field labels of the entity type, so they do
    // not depend on a run being on the page.
    $definitions = $this->fieldManager->getBaseFieldDefinitions('sitehealth_scan_run');
    $build = [
      '#theme' => 'sitehealth_scan_history',
      '#header' => $this->header($this->t('Scan history'), $project),
      '#rows' => $rows,
      '#pager' => $pager,
      '#empty' => $empty,
      '#labels' => [
        'caption' => (string) $this->t('Scan history'),
        'created' => $this->fieldTitle($definitions, 'created'),
        'status' => $this->fieldTitle($definitions, 'status'),
        'trigger' => $this->fieldTitle($definitions, 'trigger'),
        'triggered_by' => $this->fieldTitle($definitions, 'triggered_by'),
        'pages_ok' => $this->fieldTitle($definitions, 'pages_ok'),
        'pages_failed' => $this->fieldTitle($definitions, 'pages_failed'),
        'metrics' => $this->metricLabels(),
        'issues_open' => $this->fieldTitle($definitions, 'issues_open'),
        'issues_new' => $this->fieldTitle($definitions, 'issues_new'),
        'issues_fixed' => $this->fieldTitle($definitions, 'issues_fixed'),
        'none' => '—',
      ],
    ];
    $build['#cache'] = [
      'contexts' => $cacheability->getCacheContexts(),
      'tags' => $cacheability->getCacheTags(),
      'max-age' => $cacheability->getCacheMaxAge(),
    ];
    return $build;
  }

  /**
   * The delta of a score to the previous completed run, or NULL.
   *
   * Text with a sign, so a change is not conveyed by colour alone. Without a
   * value on either side there is no delta.
   */
  private function delta(string $current, ?string $previous): ?string {
    if ($current === '' || $previous === NULL || $previous === '') {
      return NULL;
    }
    $delta = round((float) $current - (float) $previous, 2);
    // Rounding noise below half a hundredth is no change.
    if (abs($delta) < 0.005) {
      return '±0';
    }
    $magnitude = rtrim(rtrim(number_format(abs($delta), 2, '.', ''), '0'), '.');
    return ($delta > 0 ? '+' : "\u{2212}") . $magnitude;
  }

  /**
   * A short date, only when the timestamp is set.
   */
  private function date(ScanRun $run, string $field): ?string {
    $timestamp = (int) $run->get($field)->getString();
    return $timestamp === 0 ? NULL : $this->dateFormatter->format($timestamp, 'short');
  }

  /**
   * The translated label of a run's list field.
   */
  private function fieldLabel(ScanRun $run, string $field): string {
    $allowed = $run->getFieldDefinition($field)?->getSetting('allowed_values');
    $value = $run->get($field)->getString();
    $label = is_array($allowed) ? ($allowed[$value] ?? NULL) : NULL;
    return is_string($label) || $label instanceof \Stringable ? (string) $label : $value;
  }

  /**
   * The translated title of a run field; the fallback is the field name.
   *
   * @param array<array-key, \Drupal\Core\Field\FieldDefinitionInterface> $definitions
   *   The base field definitions of the scan run, keyed by field name.
   * @param string $field
   *   The field name.
   */
  private function fieldTitle(array $definitions, string $field): string {
    $label = ($definitions[$field] ?? NULL)?->getLabel();
    return is_string($label) || $label instanceof \Stringable ? (string) $label : $field;
  }

  /**
   * The translated label of a score, by its key.
   */
  private function metricLabel(string $key): string {
    return (string) match ($key) {
      'accessibility' => $this->t('Accessibility'),
      'best_practices' => $this->t('Best practices', [], ['context' => 'Sitehealth screens']),
      'seo' => $this->t('SEO', [], ['context' => 'Sitehealth screens']),
      default => $this->t('Performance', [], ['context' => 'Sitehealth screens']),
    };
  }

  /**
   * The labels of the four scores, keyed like the scores themselves.
   *
   * @return array<string, string>
   *   The labels.
   */
  private function metricLabels(): array {
    $labels = [];
    foreach (self::METRICS as $key) {
      $labels[$key] = $this->metricLabel($key);
    }
    return $labels;
  }

}
