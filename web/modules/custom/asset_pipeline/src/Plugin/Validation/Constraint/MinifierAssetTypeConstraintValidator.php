<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Plugin\Validation\Constraint;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates the AssetPipelineMinifierAssetType constraint.
 */
final class MinifierAssetTypeConstraintValidator extends ConstraintValidator {

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    \assert($constraint instanceof MinifierAssetTypeConstraint);
    // A missing plugin is PluginExists' violation, not this one's.
    if (!\is_string($value) || !$constraint->minifiers->hasDefinition($value)) {
      return;
    }
    if (!$constraint->minifiers->supports($value, $constraint->assetType)) {
      $this->context->addViolation($constraint->message, [
        '@plugin_id' => $value,
        '@asset_type' => $constraint->assetType,
      ]);
    }
  }

}
