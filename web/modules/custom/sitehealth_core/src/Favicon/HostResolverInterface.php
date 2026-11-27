<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Favicon;

/**
 * Resolves a host name to its IP addresses.
 */
interface HostResolverInterface {

  /**
   * Returns the IPv4 and IPv6 addresses of a host.
   *
   * @param string $host
   *   The host name, or an IP literal.
   *
   * @return list<string>
   *   The addresses; empty when the host does not resolve.
   */
  public function resolve(string $host): array;

}
