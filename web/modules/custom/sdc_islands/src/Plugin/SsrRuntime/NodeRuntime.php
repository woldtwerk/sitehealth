<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Plugin\SsrRuntime;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\sdc_islands\Attribute\SsrRuntime;
use Drupal\sdc_islands\SsrRuntime\SsrRuntimeBase;

/**
 * Node.js, the default runtime.
 *
 * The SSR scripts install their module resolution with module.registerHooks()
 * by importing ssr/resolve.mjs, so the command needs no flags. The sidecar
 * runs with Node's permission model (see .ddev/config.sdc-islands-ssr.yaml).
 */
#[SsrRuntime(
  id: 'node',
  label: new TranslatableMarkup('Node.js'),
  description: new TranslatableMarkup('Sandboxed by its permission model: read-only file access, no child processes, an empty environment; component code cannot use fetch() or node: built-ins.'),
)]
final class NodeRuntime extends SsrRuntimeBase {

  /**
   * {@inheritdoc}
   */
  protected function configName(): string {
    return 'sdc_islands.ssr_runtime.node';
  }

}
