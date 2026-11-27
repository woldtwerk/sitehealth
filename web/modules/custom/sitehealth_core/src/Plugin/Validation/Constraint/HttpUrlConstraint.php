<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Requires an absolute http or https URL without credentials.
 */
#[Constraint(
  id: 'SitehealthHttpUrl',
  label: new TranslatableMarkup('HTTP(S) URL', [], ['context' => 'Validation']),
)]
class HttpUrlConstraint extends SymfonyConstraint {

  /**
   * The violation message.
   */
  public string $message = 'The URL %value must be an absolute http or https address without user name, password or fragment.';

}
