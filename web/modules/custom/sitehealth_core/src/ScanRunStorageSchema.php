<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;

/**
 * Adds the index for the scan run queries of a project.
 */
final class ScanRunStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * {@inheritdoc}
   *
   * @return array<mixed>
   *   The schema, by table.
   */
  protected function getEntitySchema(ContentEntityTypeInterface $entity_type, $reset = FALSE): array {
    $schema = parent::getEntitySchema($entity_type, $reset);
    $base_table = $this->storage->getBaseTable();
    // The latest run of a project, the active run (status) and the history
    // (created) all start from one project.
    $table = $schema[$base_table] ?? [];
    if (!is_array($table)) {
      return $schema;
    }
    $indexes = is_array($table['indexes'] ?? NULL) ? $table['indexes'] : [];
    $indexes['sitehealth_scan_run__project_status_created'] = ['project', 'status', 'created'];
    $table['indexes'] = $indexes;
    $schema[$base_table] = $table;
    return $schema;
  }

}
