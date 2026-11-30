<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Drush\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\sitehealth_core\Entity\ScanRun;
use Drupal\sitehealth_core\Scan\ScanManager;
use Drush\Commands\AutowireTrait;
use Drush\Style\DrushStyle;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Cancels a stuck scan run from the command line.
 */
#[AsCommand(
  name: self::NAME,
  description: 'Cancel a scan run, dropping its worker jobs.',
)]
final class ScanCancelCommand extends Command {

  use AutowireTrait;

  public const NAME = 'sitehealth:scan-cancel';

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
    $this->addArgument('run_id', InputArgument::REQUIRED, 'The ID of the scan run to cancel.');
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $io = new DrushStyle($input, $output);
    $argument = $input->getArgument('run_id');
    $run_id = is_scalar($argument) ? (int) $argument : 0;
    $run = $run_id > 0
      ? $this->entityTypeManager->getStorage('sitehealth_scan_run')->load($run_id)
      : NULL;
    if (!$run instanceof ScanRun) {
      $io->error(sprintf('Scan run %s does not exist.', is_scalar($argument) ? (string) $argument : ''));
      return self::FAILURE;
    }
    $this->scanManager->cancel($run);
    $io->success(sprintf('Cancelled scan run %d.', $run_id));
    return self::SUCCESS;
  }

}
