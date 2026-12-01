<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Drush\Commands;

use Drupal\asset_pipeline\Build\Builder;
use Drupal\importmap_polyfill\ImportMapResolver;
use Drush\Commands\AutowireTrait;
use Drush\Style\DrushStyle;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Builds the compiled modules: the deployment step of the asset pipeline.
 */
#[AsCommand(
  name: self::NAME,
  description: 'Bundle all TS/TSX/JSX entries with the configured transpiler and switch to the new build.',
  aliases: ['apb'],
)]
final class BuildCommand extends Command {

  use AutowireTrait;

  public const NAME = 'asset-pipeline:build';

  /**
   * Constructs the command.
   *
   * @param \Drupal\asset_pipeline\Build\Builder $builder
   *   The builder.
   * @param \Drupal\importmap_polyfill\ImportMapResolver|null $importMapResolver
   *   The import map, when importmap_polyfill is installed: building it
   *   vendors the npm packages it maps.
   */
  public function __construct(
    #[Autowire(service: 'asset_pipeline.builder')]
    private readonly Builder $builder,
    #[Autowire(service: 'importmap_polyfill.resolver')]
    private readonly ?ImportMapResolver $importMapResolver = NULL,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->addUsage(self::NAME);
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $io = new DrushStyle($input, $output);
    try {
      $manifest = $this->builder->build();
    }
    catch (\Throwable $e) {
      $io->error($e->getMessage());
      return self::FAILURE;
    }
    // Vendoring happens while the import map is built: do it now rather than
    // on the first page request. A cached map was vendored when it was built.
    $this->importMapResolver?->getImportMap();
    // The build is current, but pages leave these stylesheets out: fail the
    // deployment step so someone looks at the log.
    $failed = array_keys(array_filter($manifest->stylesheets, static fn(string $file): bool => $file === ''));
    if ($failed !== []) {
      $io->error(\sprintf(
        'Built build %s, but these stylesheets failed to compile and are left out of pages (see the log): %s',
        $manifest->buildId,
        implode(', ', $failed)
      ));
      return self::FAILURE;
    }
    $io->success(\sprintf(
      'Built %d entries and %d stylesheets with %s into build %s.',
      \count($manifest->entries),
      \count($manifest->stylesheets),
      $manifest->transpiler,
      $manifest->buildId
    ));
    return self::SUCCESS;
  }

}
