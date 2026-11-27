<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\ContentEntityDeleteForm;
use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\Core\Entity\EntityChangedTrait;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Routing\DefaultHtmlRouteProvider;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\sitehealth_core\ProjectAccessControlHandler;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\EntityOwnerTrait;

/**
 * A website to scan, with the users who may see its results.
 *
 * The include and exclude patterns are lists with one pattern per line. A
 * pattern is matched against the path (and query) of a URL on the base URL's
 * host: without wildcard it is a prefix of the path ("/blog" matches "/blog"
 * and "/blog/post"), "*" stands for any characters including "/", "?" for one
 * character. No regular expressions. Every pattern starts with "/".
 */
#[ContentEntityType(
  id: 'sitehealth_project',
  label: new TranslatableMarkup('Project'),
  label_collection: new TranslatableMarkup('Projects'),
  label_singular: new TranslatableMarkup('project'),
  label_plural: new TranslatableMarkup('projects'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'label' => 'name',
    'owner' => 'uid',
  ],
  handlers: [
    'access' => ProjectAccessControlHandler::class,
    'form' => [
      'default' => ContentEntityForm::class,
      'add' => ContentEntityForm::class,
      'edit' => ContentEntityForm::class,
      'delete' => ContentEntityDeleteForm::class,
    ],
    // Generates the add, edit and delete routes from the link templates below.
    // Not the admin provider: the screens are app pages, not /admin routes.
    'route_provider' => [
      'html' => DefaultHtmlRouteProvider::class,
    ],
  ],
  links: [
    'add-form' => '/projects/add',
    'edit-form' => '/projects/{sitehealth_project}/settings',
    'delete-form' => '/projects/{sitehealth_project}/delete',
    // Its route is not generated (no list builder): sitehealth_ui provides the
    // list page as entity.sitehealth_project.collection. There is no
    // canonical template on purpose: the project dashboard is a sitehealth_ui
    // route that takes the project as {project}.
    'collection' => '/projects',
  ],
  admin_permission: ProjectAccessControlHandler::ADMIN_PERMISSION,
  base_table: 'sitehealth_project',
  label_count: [
    'singular' => '@count project',
    'plural' => '@count projects',
  ],
)]
class Project extends ContentEntityBase implements EntityOwnerInterface, EntityChangedInterface {

  use EntityChangedTrait;
  use EntityOwnerTrait;

  /**
   * The schedule values.
   */
  public const SCHEDULES = ['none', 'daily', 'weekly', 'monthly'];

  /**
   * Tells whether the account is a member of the project.
   */
  public function isMember(AccountInterface $account): bool {
    return $account->isAuthenticated() && in_array((int) $account->id(), $this->getMemberIds(), TRUE);
  }

  /**
   * Returns the IDs of the member users.
   *
   * @return list<int>
   *   The user IDs.
   */
  public function getMemberIds(): array {
    $ids = [];
    foreach ($this->get('members') as $item) {
      $id = $item->get('target_id')->getValue();
      if (is_numeric($id)) {
        $ids[] = (int) $id;
      }
    }
    return $ids;
  }

  /**
   * Returns the URI of the stored favicon, if there is one.
   */
  public function getFaviconUri(): ?string {
    $uri = $this->get('favicon')->value;
    return is_string($uri) && $uri !== '' ? $uri : NULL;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<\Drupal\Core\Field\FieldDefinitionInterface>
   *   The base field definitions.
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields += static::ownerBaseFieldDefinitions($entity_type);

    $fields['name'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Project name'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 255)
      ->setDisplayOptions('form', ['type' => 'string_textfield', 'weight' => 0]);

    $fields['base_url'] = BaseFieldDefinition::create('uri')
      ->setLabel(new TranslatableMarkup('Base URL'))
      ->setDescription(new TranslatableMarkup(
        'The address of the site to scan, for example https://www.example.com. Only http and https, no credentials.'
      ))
      ->setRequired(TRUE)
      ->addPropertyConstraints('value', ['SitehealthHttpUrl' => []])
      ->setDisplayOptions('form', ['type' => 'uri', 'weight' => 1]);

    $fields['members'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Members'))
      ->setDescription(new TranslatableMarkup('Users who may see this project and start scans.'))
      ->setSetting('target_type', 'user')
      ->setCardinality(BaseFieldDefinition::CARDINALITY_UNLIMITED)
      ->setDisplayOptions('form', ['type' => 'entity_reference_autocomplete_tags', 'weight' => 2]);

    $fields['page_limit'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Page limit'))
      ->setDescription(new TranslatableMarkup('The most pages one scan visits.'))
      ->setRequired(TRUE)
      ->setSettings(['min' => 1, 'max' => 10000])
      ->setDefaultValue(500)
      ->setDisplayOptions('form', ['type' => 'number', 'weight' => 3]);

    $fields['include_patterns'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Include patterns'))
      ->setDescription(new TranslatableMarkup(
        'One path per line, for example /blog (start of the path); * stands for any text, ? for one character. Empty: all pages.'
      ))
      ->setDisplayOptions('form', ['type' => 'string_textarea', 'weight' => 4]);

    $fields['exclude_patterns'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Exclude patterns'))
      ->setDescription(new TranslatableMarkup(
        'One path pattern per line, in the same format as the include patterns. Matching pages are not scanned.'
      ))
      ->setDisplayOptions('form', ['type' => 'string_textarea', 'weight' => 5]);

    $fields['schedule'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Schedule'))
      ->setDescription(new TranslatableMarkup('How often a scan starts by itself.'))
      ->setRequired(TRUE)
      ->setSetting('allowed_values', [
        'none' => new TranslatableMarkup('No schedule'),
        'daily' => new TranslatableMarkup('Daily'),
        'weekly' => new TranslatableMarkup('Weekly'),
        'monthly' => new TranslatableMarkup('Monthly'),
      ])
      ->setDefaultValue('weekly')
      ->setDisplayOptions('form', ['type' => 'options_select', 'weight' => 6]);

    $fields['audit_desktop'] = BaseFieldDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Desktop audit'))
      ->setDescription(new TranslatableMarkup('Audit every page for desktop as well as for mobile.'))
      ->setDefaultValue(FALSE)
      ->setDisplayOptions('form', ['type' => 'boolean_checkbox', 'settings' => ['display_label' => TRUE], 'weight' => 7]);

    // Not in the form: the favicon queue worker sets it (the local copy of the
    // site's icon, see FaviconQueueWorker).
    $fields['favicon'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Favicon'))
      ->setSetting('max_length', 255);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Created'));

    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(new TranslatableMarkup('Changed'));

    return $fields;
  }

}
