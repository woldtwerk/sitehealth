<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Plugin\Validation\Constraint;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates the HttpUrl constraint.
 */
class HttpUrlConstraintValidator extends ConstraintValidator {

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    if (!$constraint instanceof HttpUrlConstraint) {
      return;
    }
    // An empty value is the business of the "required" check.
    if ($value === NULL || $value === '') {
      return;
    }
    if (!is_string($value) || !self::isHttpUrl($value)) {
      $this->context->addViolation($constraint->message, ['%value' => is_scalar($value) ? (string) $value : '']);
    }
  }

  /**
   * Tells whether the string is an absolute http(s) URL the worker may visit.
   *
   * The host must be ASCII (punycode for internationalized names) or a
   * bracketed IPv6 address. Credentials and fragments are refused: a user
   * name or password would end up in logs and reports.
   */
  public static function isHttpUrl(string $url): bool {
    // Whitespace and control characters, which parse_url() lets through.
    if (preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
      return FALSE;
    }
    $parts = parse_url($url);
    if ($parts === FALSE) {
      return FALSE;
    }
    if (!in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], TRUE)) {
      return FALSE;
    }
    if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || str_contains($url, '#')) {
      return FALSE;
    }
    $host = $parts['host'] ?? '';
    return preg_match('/^(?:[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?|\[[0-9a-f:.]+\])$/i', $host) === 1;
  }

}
