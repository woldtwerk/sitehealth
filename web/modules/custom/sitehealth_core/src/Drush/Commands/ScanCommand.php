<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Drush\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Scan\ActiveScanException;
use Drupal\sitehealth_core\Scan\ScanManager;
use Drush\Commands\AutowireTrait;
use Drush\Style\DrushStyle;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Starts a scan from the command line.
 */
#[AsCommand(
  name: self::NAME,
  description: 'Start a crawl of a project and print the scan run ID.',
)]
final class ScanCommand extends Command {

  use AutowireTrait;

  public const NAME = 'sitehealth:scan';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ScanManager $scanManager,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->addArgument('project_id', InputArgument::REQUIRED, 'The ID of the project to scan.');
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $io = new DrushStyle($input, $output);
    $argument = $input->getArgument('project_id');
    $project_id = is_scalar($argument) ? (int) $argument : 0;
    $project = $project_id > 0
      ? $this->entityTypeManager->getStorage('sitehealth_project')->load($project_id)
      : NULL;
    if (!$project instanceof Project) {
      $io->error(sprintf('Project %s does not exist.', is_scalar($argument) ? (string) $argument : ''));
      return self::FAILURE;
    }
    try {
      $run = $this->scanManager->start($project);
    }
    catch (ActiveScanException) {
      $io->error(sprintf('Project %s already has an active scan.', $project_id));
      return self::FAILURE;
    }
    $io->success(sprintf('Started scan run %d.', $run->id()));
    return self::SUCCESS;
  }

}
