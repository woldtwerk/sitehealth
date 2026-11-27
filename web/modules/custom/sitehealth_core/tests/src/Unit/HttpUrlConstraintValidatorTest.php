<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_core\Unit;

use Drupal\sitehealth_core\Plugin\Validation\Constraint\HttpUrlConstraint;
use Drupal\sitehealth_core\Plugin\Validation\Constraint\HttpUrlConstraintValidator;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Tests the http(s) URL constraint validator.
 */
#[Group('sitehealth_core')]
final class HttpUrlConstraintValidatorTest extends UnitTestCase {

  /**
   * Provides URLs and whether they are valid.
   *
   * @return array<string, array{string, bool}>
   *   The URL and its validity.
   */
  public static function urlProvider(): array {
    return [
      'https' => ['https://www.example.com', TRUE],
      'http with port, path and query' => ['http://example.com:8080/a/b?x=1', TRUE],
      'upper case scheme' => ['HTTPS://Example.com', TRUE],
      'ipv4' => ['http://192.0.2.1/', TRUE],
      'ipv6' => ['http://[2001:db8::1]/', TRUE],
      'punycode' => ['https://xn--bcher-kva.example', TRUE],
      'ftp' => ['ftp://example.com', FALSE],
      'javascript' => ['javascript:alert(1)', FALSE],
      'file' => ['file:///etc/passwd', FALSE],
      'relative' => ['/path', FALSE],
      'no scheme' => ['example.com', FALSE],
      'no host' => ['https:///path', FALSE],
      'credentials' => ['https://user:secret@example.com', FALSE],
      'user only' => ['https://user@example.com', FALSE],
      'fragment' => ['https://example.com/#top', FALSE],
      'space' => ['https://exa mple.com', FALSE],
      'newline' => ["https://example.com/\nX: y", FALSE],
      'unicode host' => ['https://bücher.example', FALSE],
      'empty host label chars' => ['https://exa_mple.com', FALSE],
    ];
  }

  /**
   * Tests the URL check.
   */
  #[DataProvider('urlProvider')]
  public function testIsHttpUrl(string $url, bool $valid): void {
    $this->assertSame($valid, HttpUrlConstraintValidator::isHttpUrl($url));
  }

  /**
   * Tests that the validator reports an invalid URL once, and ignores empty.
   */
  public function testValidate(): void {
    $constraint = new HttpUrlConstraint();
    $context = $this->createMock(ExecutionContextInterface::class);
    $context->expects($this->once())
      ->method('addViolation')
      ->with($constraint->message, ['%value' => 'ftp://example.com']);
    $validator = new HttpUrlConstraintValidator();
    $validator->initialize($context);
    $validator->validate('ftp://example.com', $constraint);
    $validator->validate('https://example.com', $constraint);
    $validator->validate('', $constraint);
    $validator->validate(NULL, $constraint);
  }

}
