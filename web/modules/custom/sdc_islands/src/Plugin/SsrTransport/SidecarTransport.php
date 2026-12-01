<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Plugin\SsrTransport;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\sdc_islands\Attribute\SsrTransport;
use Drupal\sdc_islands\Ssr\CircuitBreaker;
use Drupal\sdc_islands\Ssr\SidecarEndpoint;
use Drupal\sdc_islands\Ssr\SsrResult;
use Drupal\sdc_islands\SsrRuntime\SsrRuntimeInterface;
use Drupal\sdc_islands\SsrTransport\SsrTransportBase;
use GuzzleHttp\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Talks to the runtime's long-running daemon (ssr/server.mjs) over HTTP.
 *
 * Each runtime listens on its own endpoint (see the runtime plugins and
 * .ddev/config.sdc-islands-ssr.yaml). No answer returns NULL (a transient
 * outage) and an answer without a result returns SsrResult::failure() (the
 * component could not render); either way callers fall back to client-only
 * rendering, but only NULL is retried soon (see SsrFallback). A connection
 * failure or timeout is reported to the circuit breaker, which skips the
 * sidecar for the rest of the request and, after repeated failures, for a
 * while across requests: a down sidecar must not cost the timeout per island.
 * The sidecar's own failure answers count the same (see FAILURE_STATUSES): it
 * could not render in time or at all (503, 504) or rejects Drupal's secret
 * (403, a misconfiguration that stays until it is fixed). Any other HTTP
 * answer, also an error for one component (500), means the transport is
 * healthy: only that island renders client-only, and it is a failure result,
 * not NULL.
 *
 * The sidecar imports and runs the modules a request names, so it accepts
 * renders only with the shared secret it was started with
 * (SDC_ISLANDS_SSR_SECRET). This plugin sends
 * $settings['sdc_islands_ssr_secret'] in the SECRET_HEADER header.
 */
#[SsrTransport(
  id: 'sidecar',
  label: new TranslatableMarkup('Sidecar'),
  description: new TranslatableMarkup('One long-running process per runtime answers over HTTP. It pays process start-up and module loading once; each island then costs a local HTTP request.'),
)]
final class SidecarTransport extends SsrTransportBase {

  /**
   * The request header that carries the shared secret.
   */
  public const SECRET_HEADER = 'X-SDC-Islands-Secret';

  /**
   * Sidecar answers that count as a transport failure for the breaker.
   */
  private const FAILURE_STATUSES = [403, 503, 504];

  /**
   * Constructs the plugin.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \GuzzleHttp\ClientInterface $httpClient
   *   The HTTP client, used for calls to the sidecar only.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   Reads the timeout.
   * @param \Drupal\Core\Site\Settings $settings
   *   The deployment override of the timeout and the shared secret.
   * @param \Psr\Log\LoggerInterface $logger
   *   Logs runtime failures.
   * @param \Drupal\sdc_islands\Ssr\CircuitBreaker $breaker
   *   Skips a sidecar that keeps failing.
   * @param bool|null $unixSocketSupport
   *   Whether cURL Unix sockets may be used; NULL detects the PHP capability.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected readonly ClientInterface $httpClient,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly Settings $settings,
    protected readonly LoggerInterface $logger,
    protected readonly CircuitBreaker $breaker,
    protected readonly ?bool $unixSocketSupport = NULL,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $http_client = $container->get('http_client');
    $config_factory = $container->get('config.factory');
    $settings = $container->get('settings');
    $logger = $container->get('logger.channel.sdc_islands');
    $breaker = $container->get('sdc_islands.ssr_circuit_breaker');
    \assert(
      $http_client instanceof ClientInterface
      && $config_factory instanceof ConfigFactoryInterface
      && $settings instanceof Settings
      && $logger instanceof LoggerInterface
      && $breaker instanceof CircuitBreaker
    );
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $http_client,
      $config_factory,
      $settings,
      $logger,
      $breaker
    );
  }

  /**
   * {@inheritdoc}
   */
  public function render(array $payload, SsrRuntimeInterface $runtime): ?array {
    $endpoint = $runtime->sidecarEndpoint();
    $key = $this->breakerKey($runtime);
    // isOpen() last: in the half-open state it makes this request the probe.
    if ($endpoint === NULL || $this->breaker->isOpen($key)) {
      return NULL;
    }

    try {
      $response = $this->request('POST', $endpoint, '/render', [
        'json' => $payload,
        'headers' => $this->secretHeaders(),
        'connect_timeout' => 0.2,
        'timeout' => self::timeout($this->configFactory, $this->settings),
        'http_errors' => FALSE,
      ]);
      $data = json_decode((string) $response->getBody(), TRUE);
      if (\in_array($response->getStatusCode(), self::FAILURE_STATUSES, TRUE)) {
        throw new \RuntimeException(\sprintf(
          'HTTP %d: %s',
          $response->getStatusCode(),
          \is_array($data) && \is_scalar($data['error'] ?? NULL) ? (string) $data['error'] : 'no details'
        ));
      }
      $this->breaker->recordSuccess($key);
      $result = SsrResult::fromData($data);
      if ($response->getStatusCode() !== 200 || $result === NULL) {
        $this->logger->warning('SSR of @module failed: @error', [
          '@module' => \is_scalar($payload['module'] ?? NULL) ? (string) $payload['module'] : '?',
          '@error' => \is_array($data) && \is_scalar($data['error'] ?? NULL)
            ? (string) $data['error']
            : (string) $response->getStatusCode(),
        ]);
        return SsrResult::failure(
          \is_array($data) && \is_scalar($data['error'] ?? NULL)
            ? (string) $data['error']
            : \sprintf('HTTP %d', $response->getStatusCode())
        );
      }
    }
    catch (\Throwable $e) {
      $this->breaker->recordFailure($key);
      $this->logger->warning('SSR runtime @runtime unavailable, rendering client-only: @message', [
        '@runtime' => $runtime->getPluginId(),
        '@message' => $e->getMessage(),
      ]);
      return NULL;
    }

    return $result;
  }

  /**
   * {@inheritdoc}
   *
   * A runtime without a sidecar endpoint switches server rendering off.
   */
  public function isEnabled(SsrRuntimeInterface $runtime): bool {
    return $runtime->sidecarEndpoint() !== NULL;
  }

  /**
   * {@inheritdoc}
   *
   * Asks the sidecar's /health with a short timeout, and whether it accepts
   * the shared secret.
   */
  public function getRequirements(SsrRuntimeInterface $runtime): array {
    $endpoint = $runtime->sidecarEndpoint();
    $id = 'sdc_islands_ssr_sidecar_' . $runtime->getPluginId();
    $title = $this->t('SSR sidecar: @runtime', ['@runtime' => $runtime->label()]);
    if ($endpoint === NULL) {
      return [
        $id => [
          'title' => $title,
          'value' => $this->t('Switched off'),
          'description' => $this->t('No sidecar endpoint is configured, so components render in the browser only.'),
          'severity' => RequirementSeverity::Error,
        ],
      ];
    }
    if (SidecarEndpoint::isUnix($endpoint) && SidecarEndpoint::isValid($endpoint) && !$this->hasUnixSocketSupport()) {
      return [
        $id => [
          'title' => $title,
          'value' => $endpoint,
          'description' => $this->t('This sidecar endpoint uses a Unix socket, but PHP cURL with Unix-socket support is not available, so components render in the browser only.'),
          'severity' => RequirementSeverity::Error,
        ],
      ];
    }
    $health = NULL;
    try {
      $response = $this->request('GET', $endpoint, '/health', [
        'headers' => $this->secretHeaders(),
        'connect_timeout' => 0.2,
        'timeout' => 0.5,
        'http_errors' => FALSE,
      ]);
      if ($response->getStatusCode() === 200) {
        $data = json_decode((string) $response->getBody(), TRUE);
        $health = \is_array($data) ? $data : [];
      }
    }
    catch (\Throwable) {
      // Reported below.
    }
    if ($health === NULL) {
      $description = $this->t(
        'No sidecar answers /health on @endpoint (is the daemon running?). Components render in the browser only until it does.',
        ['@endpoint' => $endpoint]
      );
      $severity = RequirementSeverity::Error;
    }
    elseif (($health['authorized'] ?? TRUE) === FALSE) {
      $description = $this->t("The sidecar rejects Drupal's shared secret, so components render in the browser only. Set the same value in <code>\$settings['sdc_islands_ssr_secret']</code> and in the sidecar's SDC_ISLANDS_SSR_SECRET environment variable.");
      $severity = RequirementSeverity::Error;
    }
    elseif (empty($health['secret'])) {
      $description = $this->t("The sidecar accepts renders without a shared secret, so any local process can make it run modules. Set the same value in <code>\$settings['sdc_islands_ssr_secret']</code> and in the sidecar's SDC_ISLANDS_SSR_SECRET environment variable.");
      $severity = RequirementSeverity::Warning;
    }
    else {
      $description = '';
      $severity = RequirementSeverity::Info;
    }
    return [
      $id => [
        'title' => $title,
        'value' => $endpoint,
        'description' => $description,
        'severity' => $severity,
      ],
    ];
  }

  /**
   * Sends one request to either kind of sidecar endpoint.
   *
   * The capability check assumes Drupal's default cURL-based Guzzle handler,
   * which it installs when ext-curl is available. A custom handler that
   * ignores the raw cURL option would only fail at connect time, which the
   * caller treats like any other sidecar outage.
   *
   * @param string $method
   *   The HTTP method.
   * @param string $endpoint
   *   The configured TCP or Unix-socket endpoint.
   * @param string $path
   *   The sidecar path.
   * @param array<string, mixed> $options
   *   Headers, timeouts, payload and other common request options.
   *
   * @throws \RuntimeException
   *   If a Unix socket is configured without the required cURL capability.
   */
  private function request(string $method, string $endpoint, string $path, array $options): ResponseInterface {
    [$uri, $endpoint_options] = SidecarEndpoint::request($endpoint, $path);
    if (isset($endpoint_options['curl']) && !$this->hasUnixSocketSupport()) {
      throw new \RuntimeException(
        'Unix sidecar endpoints require the PHP cURL extension with Unix-socket support and a cURL-based Guzzle handler.'
      );
    }
    return $this->httpClient->request($method, $uri, array_replace($options, $endpoint_options));
  }

  /**
   * Whether this PHP build can send requests through a Unix socket.
   */
  private function hasUnixSocketSupport(): bool {
    return $this->unixSocketSupport ?? (\extension_loaded('curl') && \defined('CURLOPT_UNIX_SOCKET_PATH'));
  }

  /**
   * The header with the shared secret, if one is configured.
   *
   * @return array<string, string>
   *   The request headers.
   */
  private function secretHeaders(): array {
    $secret = $this->settings->get('sdc_islands_ssr_secret');
    return \is_string($secret) && $secret !== '' ? [self::SECRET_HEADER => $secret] : [];
  }

}
