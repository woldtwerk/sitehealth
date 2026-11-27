<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Favicon;

/**
 * Resolves host names through DNS.
 */
final class DnsHostResolver implements HostResolverInterface {

  /**
   * {@inheritdoc}
   */
  public function resolve(string $host): array {
    $host = trim($host, '[]');
    if (filter_var($host, FILTER_VALIDATE_IP) !== FALSE) {
      return [$host];
    }
    $addresses = [];
    foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
      $address = $record['ip'] ?? $record['ipv6'] ?? NULL;
      if (is_string($address)) {
        $addresses[] = $address;
      }
    }
    return $addresses;
  }

}
