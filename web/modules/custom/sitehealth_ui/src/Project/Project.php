<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Project;

/**
 * A project as the app shell needs it: a URL slug and a label.
 */
final class Project {

  public function __construct(
    public readonly string $slug,
    public readonly string $name,
  ) {}

}
