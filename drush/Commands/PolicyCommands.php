<?php
/**
 * @file
 * This File is scaffolded and overwritten.
 * DO NOT EDIT.
 * 
 * These commands prevent major oopsies.
 */

namespace Drush\Commands;

use Consolidation\AnnotatedCommand\CommandData;

class PolicyCommands extends DrushCommands {

  /**
   * Prevent catastrophic braino. Note that this file has to be local to the
   * machine that initiates the sql:sync command.
   *
   * @hook validate sql:sync
   *
   * @throws \Exception
   */
  public function sqlSyncValidate(CommandData $commandData): void {
    if (str_starts_with($commandData->input()->getArgument('target'), '@prod')) {
      throw new \Exception(
        dt(
          'Per !file, you may never overwrite the production database.',
          [
            '!file' => __FILE__,
          ]
        )
      );
    }
  }

  /**
   * Limit rsync operations to production site.
   *
   * @hook validate core:rsync
   *
   * @throws \Exception
   */
  public function rsyncValidate(CommandData $commandData): void {
    if (str_starts_with($commandData->input()->getArgument('target'), '@prod')) {
      throw new \Exception(
        dt(
          'Per !file, you may never rsync to the production site.',
          [
            '!file' => __FILE__,
          ]
        )
      );
    }
  }

}
