<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\sitehealth_core\ScanRunAccessControlHandler;
use Drupal\sitehealth_core\ScanRunStorageSchema;

/**
 * One scan of a project, with the aggregates computed when it completes.
 *
 * The scores are means over the successful pages and stay empty until the run
 * completes. The per-page results live in the sitehealth_page_result table.
 */
#[ContentEntityType(
  id: 'sitehealth_scan_run',
  label: new TranslatableMarkup('Scan run'),
  label_collection: new TranslatableMarkup('Scan runs'),
  label_singular: new TranslatableMarkup('scan run'),
  label_plural: new TranslatableMarkup('scan runs'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
  ],
  handlers: [
    'access' => ScanRunAccessControlHandler::class,
    'storage_schema' => ScanRunStorageSchema::class,
  ],
  admin_permission: 'administer sitehealth projects',
  base_table: 'sitehealth_scan_run',
  label_count: [
    'singular' => '@count scan run',
    'plural' => '@count scan runs',
  ],
)]
class ScanRun extends ContentEntityBase {

  /**
   * The scan run states, in the order of their life cycle.
   */
  public const STATUSES = ['queued', 'running', 'completed', 'failed', 'cancelled'];

  /**
   * {@inheritdoc}
   *
   * @return array<string, \Drupal\Core\Field\FieldDefinitionInterface>
   *   The base field definitions.
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['project'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Project'))
      ->setSetting('target_type', 'sitehealth_project')
      ->setRequired(TRUE);

    $fields['status'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Scan status'))
      ->setRequired(TRUE)
      ->setSetting('allowed_values', [
        'queued' => new TranslatableMarkup('Queued'),
        'running' => new TranslatableMarkup('Running'),
        'completed' => new TranslatableMarkup('Completed'),
        'failed' => new TranslatableMarkup('Failed'),
        'cancelled' => new TranslatableMarkup('Cancelled'),
      ])
      ->setDefaultValue('queued');

    $fields['trigger'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Scan trigger'))
      ->setRequired(TRUE)
      ->setSetting('allowed_values', [
        'manual' => new TranslatableMarkup('Manual'),
        'schedule' => new TranslatableMarkup('Scheduled'),
      ])
      ->setDefaultValue('manual');

    $fields['triggered_by'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Triggered by'))
      ->setSetting('target_type', 'user');

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Created'));

    $fields['started'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(new TranslatableMarkup('Started'));

    $fields['finished'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(new TranslatableMarkup('Finished'));

    $fields['score_performance'] = self::scoreField(new TranslatableMarkup('Performance score'));
    $fields['score_accessibility'] = self::scoreField(new TranslatableMarkup('Accessibility score'));
    $fields['score_best_practices'] = self::scoreField(new TranslatableMarkup('Best practices score'));
    $fields['score_seo'] = self::scoreField(new TranslatableMarkup('SEO score'));

    $fields['pages_total'] = self::counterField(new TranslatableMarkup('Pages total'));
    $fields['pages_ok'] = self::counterField(new TranslatableMarkup('Pages scanned successfully'));
    $fields['pages_failed'] = self::counterField(new TranslatableMarkup('Pages failed'));
    $fields['issues_open'] = self::counterField(new TranslatableMarkup('Open issues'));
    $fields['issues_new'] = self::counterField(new TranslatableMarkup('New issues'));
    $fields['issues_fixed'] = self::counterField(new TranslatableMarkup('Fixed issues'));

    $fields['error'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Error message'));

    return $fields;
  }

  /**
   * Creates a score field: a nullable decimal of 0 to 100 with two decimals.
   */
  private static function scoreField(TranslatableMarkup $label): BaseFieldDefinition {
    return BaseFieldDefinition::create('decimal')
      ->setLabel($label)
      ->setSettings(['precision' => 5, 'scale' => 2]);
  }

  /**
   * Creates a counter field: an integer that starts at 0.
   */
  private static function counterField(TranslatableMarkup $label): BaseFieldDefinition {
    return BaseFieldDefinition::create('integer')
      ->setLabel($label)
      ->setSetting('unsigned', TRUE)
      ->setDefaultValue(0);
  }

}
