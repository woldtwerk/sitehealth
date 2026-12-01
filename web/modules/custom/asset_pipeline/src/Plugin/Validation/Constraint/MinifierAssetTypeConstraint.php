<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Plugin\Validation\Constraint;

use Drupal\asset_pipeline\Minifier\MinifierPluginManager;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;
use Symfony\Component\Validator\Exception\MissingOptionsException;

/**
 * Checks that a Minifier plugin declares the asset type it is selected for.
 *
 * PluginExists only checks that the plugin exists; a CSS-only minifier must
 * not be stored in asset_pipeline.settings:minifier.js.
 */
#[Constraint(
  id: 'AssetPipelineMinifierAssetType',
  label: new TranslatableMarkup('Minifier supports the asset type', [], ['context' => 'Validation'])
)]
final class MinifierAssetTypeConstraint extends SymfonyConstraint implements ContainerFactoryPluginInterface {

  /**
   * Constructs the constraint.
   *
   * @param \Drupal\asset_pipeline\Minifier\MinifierPluginManager $minifiers
   *   The minifier plugin manager.
   * @param string $assetType
   *   The asset type: 'css' or 'js'.
   * @param string $message
   *   The violation message.
   * @param array<string>|null $groups
   *   The groups that the constraint belongs to.
   * @param mixed $payload
   *   Domain-specific data attached to a constraint.
   */
  public function __construct(
    public readonly MinifierPluginManager $minifiers,
    public string $assetType,
    public string $message = "The '@plugin_id' minifier cannot minify @asset_type.",
    ?array $groups = NULL,
    mixed $payload = NULL,
  ) {
    parent::__construct(NULL, $groups, $payload);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The constraint options.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $minifiers = $container->get('plugin.manager.asset_pipeline.minifier');
    \assert($minifiers instanceof MinifierPluginManager);
    $asset_type = $configuration['assetType'] ?? NULL;
    if (!\is_string($asset_type)) {
      throw new MissingOptionsException(
        \sprintf('The option "assetType" must be set for constraint "%s".', static::class),
        ['assetType']
      );
    }
    return new static($minifiers, $asset_type);
  }

  /**
   * {@inheritdoc}
   */
  public function getDefaultOption(): string {
    return 'assetType';
  }

  /**
   * {@inheritdoc}
   *
   * @return list<string>
   *   The required options.
   */
  public function getRequiredOptions(): array {
    return ['assetType'];
  }

}
