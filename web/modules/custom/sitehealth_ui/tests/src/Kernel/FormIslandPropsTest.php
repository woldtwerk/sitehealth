<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_ui\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityFormBuilderInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use Drupal\sdc_islands\Ssr\DataFetcher;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_ui\Form\FormIslandProps;
use Drupal\sitehealth_ui\Hook\FormHooks;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\User;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the props add and edit hand to the `sitehealth:entity-form` island.
 *
 * @group sitehealth_ui
 */
class FormIslandPropsTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'options', 'sitehealth_core', 'sitehealth_ui'];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register(DataFetcher::class)->setSynthetic(TRUE);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('sitehealth_project');
    // Takes uid 1, which bypasses every access check.
    User::create(['name' => 'root', 'status' => 1])->save();
    $this->installConfig(['system']);
    $this->setCurrentUser($this->createUser(['administer sitehealth projects']));
  }

  /**
   * Builds the add form of a project.
   *
   * @return array<mixed>
   *   The built form.
   */
  private function addForm(): array {
    $builder = $this->container->get('entity.form_builder');
    $this->assertInstanceOf(EntityFormBuilderInterface::class, $builder);
    return $builder->getForm(Project::create([]), 'add');
  }

  /**
   * Builds the edit form of a saved project, on its settings page.
   *
   * @return array{\Drupal\sitehealth_core\Entity\Project, array<mixed>}
   *   The project and the built form.
   */
  private function editForm(): array {
    $project = Project::create([
      'name' => 'Alpha',
      'base_url' => 'https://alpha.example.com',
      'members' => [
        $this->createUser([], 'Alice'),
        $this->createUser([], 'Doe, John'),
      ],
      'audit_desktop' => TRUE,
      'schedule' => 'monthly',
      'page_limit' => 42,
    ]);
    $project->save();

    // The form action is the URI of the main request.
    $stack = $this->container->get('request_stack');
    $request = Request::create('/projects/' . $project->id() . '/settings');
    $request->setSession($stack->pop()->getSession());
    $stack->push($request);

    $builder = $this->container->get('entity.form_builder');
    $this->assertInstanceOf(EntityFormBuilderInterface::class, $builder);
    return [$project, $builder->getForm($project, 'edit')];
  }

  /**
   * Renders the island's props, which replaces the placeholders in them.
   *
   * The island component is not rendered here (it needs the asset build); its
   * props stand in for it.
   *
   * @param array<mixed> $form
   *   The built form.
   *
   * @return array<string, mixed>
   *   The props.
   */
  private function renderProps(array $form): array {
    $build = FormHooks::renderIsland($form);
    $build['island'] = ['#markup' => Markup::create(Json::encode($build['island']['#props']))];
    $html = (string) $this->container->get('renderer')->renderRoot($build);
    $this->assertStringNotContainsString('form_token_placeholder_', $html);
    $this->assertStringNotContainsString('form_action_p_', $html);
    return Json::decode(strip_tags($html));
  }

  /**
   * Returns the fields of props by name.
   *
   * @param array<string, mixed> $props
   *   The props.
   *
   * @return array<string, array<string, mixed>>
   *   The fields, keyed by name.
   */
  private function fieldsByName(array $props): array {
    $fields = [];
    foreach ($props['fields'] as $field) {
      $fields[$field['name']] = $field;
    }
    return $fields;
  }

  /**
   * Fields, kinds, names, limits, defaults and the hidden inputs.
   */
  public function testProps(): void {
    $props = FormIslandProps::fromForm($this->addForm());

    $this->assertSame('innerHTML transition:true', $props['swap']);
    $this->assertSame('#main', $props['target']);
    $this->assertSame(['name' => 'op', 'value' => 'Save'], $props['submit']);
    $hidden = array_column($props['hidden'], 'value', 'name');
    $this->assertEqualsCanonicalizing(['form_build_id', 'form_token', 'form_id'], array_keys($hidden));
    $this->assertStringStartsWith('form-', $hidden['form_build_id']);
    $this->assertNotSame('', $hidden['form_token']);
    $this->assertSame('sitehealth_project_add_form', $hidden['form_id']);
    $this->assertSame(
      ['required', 'tooLong', 'invalidUrl', 'range', 'saving', 'noResults', 'remove'],
      array_keys($props['labels']),
    );

    // The order of the form.
    $this->assertSame(
      [
        'name[0][value]',
        'base_url[0][value]',
        'members[target_id]',
        'page_limit[0][value]',
        'include_patterns[0][value]',
        'exclude_patterns[0][value]',
        'schedule',
        'audit_desktop[value]',
      ],
      array_column($props['fields'], 'name'),
    );
    $this->assertSame(
      ['text', 'url', 'tags', 'number', 'textarea', 'textarea', 'select', 'checkbox'],
      array_column($props['fields'], 'kind'),
    );
    $fields = $this->fieldsByName($props);
    foreach ($fields as $field) {
      $this->assertNull($field['errors']);
      $this->assertNotSame('', $field['id']);
    }

    $name = $fields['name[0][value]'];
    $this->assertSame('edit-name-0-value', $name['id']);
    $this->assertTrue($name['required']);
    $this->assertSame('', $name['value']);
    $this->assertSame(255, $name['maxLength']);

    $url = $fields['base_url[0][value]'];
    $this->assertSame('edit-base-url-0-value', $url['id']);
    $this->assertTrue($url['required']);
    $this->assertSame(2048, $url['maxLength']);
    $this->assertNotSame('', $url['description']);

    $members = $fields['members[target_id]'];
    $this->assertFalse($members['required']);
    $this->assertSame('', $members['value']);
    $this->assertStringStartsWith('/entity_reference_autocomplete/user/default/', $members['autocompleteUrl']);

    $limit = $fields['page_limit[0][value]'];
    $this->assertSame('500', $limit['value']);
    $this->assertSame(1, $limit['min']);
    $this->assertSame(10000, $limit['max']);
    $this->assertSame(1, $limit['step']);

    $this->assertSame(5, $fields['include_patterns[0][value]']['rows']);
    $this->assertNull($fields['include_patterns[0][value]']['maxLength']);

    $schedule = $fields['schedule'];
    $this->assertSame('weekly', $schedule['value']);
    $this->assertSame(
      [
        ['value' => 'none', 'label' => 'No schedule'],
        ['value' => 'daily', 'label' => 'Daily'],
        ['value' => 'weekly', 'label' => 'Weekly'],
        ['value' => 'monthly', 'label' => 'Monthly'],
      ],
      $schedule['options'],
    );

    $audit = $fields['audit_desktop[value]'];
    $this->assertFalse($audit['value']);
    $this->assertSame('1', $audit['returnValue']);
  }

  /**
   * The edit form: stored values, its action and the delete link.
   */
  public function testEditProps(): void {
    [$project, $form] = $this->editForm();
    $props = $this->renderProps($form);
    $path = '/projects/' . $project->id();

    $this->assertSame($path . '/settings', $props['action']);
    $this->assertSame(['url' => $path . '/delete', 'label' => 'Delete'], $props['delete']);
    $this->assertSame(
      array_column(FormIslandProps::fromForm($this->addForm())['fields'], 'name'),
      array_column($props['fields'], 'name'),
    );

    $fields = $this->fieldsByName($props);
    $this->assertSame('Alpha', $fields['name[0][value]']['value']);
    $this->assertSame('https://alpha.example.com', $fields['base_url[0][value]']['value']);
    [$first, $second] = $project->getMemberIds();
    // Core's tags string: with a comma, the label and ID are quoted together.
    $tags = 'Alice (' . $first . '), "Doe, John (' . $second . ')"';
    $this->assertSame($tags, $form['members']['widget']['target_id']['#value']);
    $this->assertSame($tags, $fields['members[target_id]']['value']);
    $this->assertSame('42', $fields['page_limit[0][value]']['value']);
    $this->assertSame('monthly', $fields['schedule']['value']);
    $this->assertTrue($fields['audit_desktop[value]']['value']);
  }

  /**
   * The add form has nothing to delete.
   */
  public function testNoDeleteLinkOnAdd(): void {
    $this->assertNull(FormIslandProps::fromForm($this->addForm())['delete']);
  }

  /**
   * The token placeholder of the form is replaced by a valid CSRF token.
   */
  public function testRenderedTokenIsValid(): void {
    $props = $this->renderProps($this->addForm());
    $hidden = array_column($props['hidden'], 'value', 'name');
    $this->assertNotSame('', $hidden['form_token']);
    // Core seeds the token with the placeholder (`#token`), see
    // FormBuilder::renderFormTokenPlaceholder().
    $seed = 'form_token_placeholder_' . Crypt::hashBase64('sitehealth_project_add_form');
    $this->assertTrue($this->container->get('csrf_token')->validate($hidden['form_token'], $seed));
  }

  /**
   * The autocomplete URL is the one of system.entity_autocomplete.
   */
  public function testAutocompleteUrl(): void {
    $members = $this->fieldsByName(FormIslandProps::fromForm($this->addForm()))['members[target_id]'];
    $path = Url::fromRoute('system.entity_autocomplete', [
      'target_type' => 'user',
      'selection_handler' => 'default',
      'selection_settings_key' => 'x',
    ])->toString();
    $this->assertSame(dirname($path), dirname($members['autocompleteUrl']));
  }

  /**
   * A failed submit: errors on exactly the two fields, the input is echoed.
   */
  public function testErrorsAfterFailedSubmit(): void {
    $formState = new FormState();
    $formObject = $this->container->get('entity_type.manager')->getFormObject('sitehealth_project', 'add');
    $formObject->setEntity(Project::create([]));
    $formState->setProgrammed()->setUserInput([
      'name' => [['value' => '']],
      'base_url' => [['value' => 'ftp://nope']],
      'page_limit' => [['value' => '500']],
      'schedule' => 'weekly',
      'op' => 'Save',
    ]);
    $form = $this->container->get('form_builder')->buildForm($formObject, $formState);
    $this->assertTrue($formState->hasAnyErrors());

    $fields = $this->fieldsByName(FormIslandProps::fromForm($form));
    $withErrors = array_keys(array_filter($fields, static fn (array $field): bool => $field['errors'] !== NULL));
    $this->assertSame(['name[0][value]', 'base_url[0][value]'], $withErrors);
    $this->assertSame('ftp://nope', $fields['base_url[0][value]']['value']);
    $this->assertSame('', $fields['name[0][value]']['value']);
    $this->assertNotSame('', $fields['base_url[0][value]']['errors']);
  }

  /**
   * An element of an unsupported type fails loudly.
   */
  public function testUnsupportedElementThrows(): void {
    $this->expectException(\LogicException::class);
    FormIslandProps::fromForm([
      'actions' => ['submit' => ['#type' => 'submit', '#name' => 'op', '#value' => 'Save']],
      'dates' => ['#type' => 'date', '#name' => 'when', '#id' => 'edit-when', '#value' => ''],
    ]);
  }

}
