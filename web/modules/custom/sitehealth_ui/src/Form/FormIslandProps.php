<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Form;

use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;

/**
 * Turns a built and processed form into the props of `sitehealth:entity-form`.
 *
 * Meant for a `#pre_render` callback: by then FormErrorHandler has set
 * `#errors` on the elements and `#value` holds the input of a failed submit.
 * Only the element types below are supported; any other visible element
 * throws, so a new widget fails loudly instead of vanishing from the form.
 */
final class FormIslandProps {

  /**
   * Builds the props.
   *
   * @param array<mixed> $form
   *   The form, built and processed.
   *
   * @return array<string, mixed>
   *   The props.
   *
   * @throws \LogicException
   *   If the form has a visible element of an unsupported type.
   */
  public static function fromForm(array $form): array {
    $hidden = [];
    $fields = [];
    self::walk($form, $hidden, $fields);

    $actions = is_array($form['actions'] ?? NULL) ? $form['actions'] : [];
    $submit = $actions['submit'] ?? NULL;
    if (!is_array($submit)) {
      throw new \LogicException('The form has no primary submit button (actions.submit).');
    }
    $attributes = is_array($form['#attributes'] ?? NULL) ? $form['#attributes'] : [];

    return [
      'action' => self::string($form['#action'] ?? ''),
      'target' => self::string($attributes['hx-target'] ?? '#main'),
      'swap' => self::string($attributes['hx-swap'] ?? 'innerHTML transition:true'),
      'hidden' => $hidden,
      'submit' => [
        'name' => self::string($submit['#name'] ?? 'op'),
        'value' => self::string($submit['#value'] ?? ''),
      ],
      'fields' => $fields,
      'delete' => self::deleteLink($actions['delete'] ?? NULL),
      'labels' => [
        'required' => (string) new TranslatableMarkup('@label is required.'),
        'tooLong' => (string) new TranslatableMarkup('@label can have at most @max characters.'),
        'invalidUrl' => (string) new TranslatableMarkup('Enter a valid http or https URL.'),
        'range' => (string) new TranslatableMarkup('@label must be between @min and @max.'),
        'saving' => (string) new TranslatableMarkup('Saving…'),
        'noResults' => (string) new TranslatableMarkup('No matches'),
        'remove' => (string) new TranslatableMarkup('Remove @label'),
      ],
    ];
  }

  /**
   * Builds the delete link of an entity form.
   *
   * Only URL and title are passed on: core's `use-ajax` dialog attributes do
   * not apply to a link the island renders.
   *
   * @param mixed $delete
   *   The `actions.delete` element, if the form has one.
   *
   * @return array{url: string, label: string}|null
   *   The link, or NULL without a link the user may follow.
   */
  private static function deleteLink(mixed $delete): ?array {
    if (!is_array($delete) || ($delete['#type'] ?? NULL) !== 'link' || !($delete['#url'] ?? NULL) instanceof Url) {
      return NULL;
    }
    $access = $delete['#access'] ?? TRUE;
    if ($access === FALSE || ($access instanceof AccessResultInterface && !$access->isAllowed())) {
      return NULL;
    }
    return ['url' => $delete['#url']->toString(), 'label' => self::string($delete['#title'] ?? '')];
  }

  /**
   * Collects the hidden inputs and the fields of an element's children.
   *
   * @param array<mixed> $element
   *   The form or an element of it.
   * @param array<int, array{name: string, value: string}> $hidden
   *   The hidden inputs.
   * @param array<int, array<string, mixed>> $fields
   *   The fields.
   */
  private static function walk(array $element, array &$hidden, array &$fields): void {
    foreach (Element::children($element, TRUE) as $key) {
      $child = is_int($key) || is_string($key) ? $element[$key] : NULL;
      if (!is_array($child) || ($child['#access'] ?? TRUE) === FALSE) {
        continue;
      }
      $type = $child['#type'] ?? NULL;
      // The page header and the buttons are not fields.
      if ($key === 'sitehealth_header' || $type === 'actions') {
        continue;
      }
      if ($type === 'hidden' || $type === 'token') {
        $hidden[] = ['name' => self::string($child['#name'] ?? $key), 'value' => self::string($child['#value'] ?? '')];
      }
      elseif ($type === 'value') {
        continue;
      }
      elseif ($type === NULL || in_array($type, ['container', 'details', 'fieldset'], TRUE)) {
        self::walk($child, $hidden, $fields);
      }
      else {
        $fields[] = self::field($child, self::string($type));
      }
    }
  }

  /**
   * Builds the props of one field.
   *
   * @param array<mixed> $el
   *   The processed element.
   * @param string $type
   *   The `#type` of the element.
   *
   * @return array<string, mixed>
   *   The field.
   */
  private static function field(array $el, string $type): array {
    $kind = match ($type) {
      'textfield' => 'text',
      'url' => 'url',
      'number' => 'number',
      'textarea' => 'textarea',
      'select' => 'select',
      'checkbox' => 'checkbox',
      'entity_autocomplete' => empty($el['#tags']) ? NULL : 'tags',
      default => NULL,
    };
    if ($kind === NULL) {
      throw new \LogicException(sprintf(
        'The element "%s" of type "%s" is not supported by the form island.',
        self::string($el['#name'] ?? ''),
        $type,
      ));
    }
    $errors = $el['#errors'] ?? NULL;
    $field = [
      'kind' => $kind,
      'name' => self::string($el['#name'] ?? ''),
      'id' => self::string($el['#id'] ?? ''),
      'label' => self::string($el['#title'] ?? ''),
      'description' => self::string($el['#description'] ?? ''),
      'required' => !empty($el['#required']),
      'value' => self::string($el['#value'] ?? ''),
      'errors' => $errors === NULL || $errors === FALSE || $errors === '' ? NULL : self::string($errors),
    ];

    switch ($kind) {
      case 'text':
      case 'url':
        $field['maxLength'] = isset($el['#maxlength']) ? self::int($el['#maxlength']) : NULL;
        break;

      case 'number':
        $field['min'] = isset($el['#min']) && is_numeric($el['#min']) ? $el['#min'] + 0 : NULL;
        $field['max'] = isset($el['#max']) && is_numeric($el['#max']) ? $el['#max'] + 0 : NULL;
        $field['step'] = isset($el['#step']) && is_numeric($el['#step']) ? $el['#step'] + 0 : NULL;
        break;

      case 'textarea':
        $field['maxLength'] = isset($el['#maxlength']) ? self::int($el['#maxlength']) : NULL;
        $field['rows'] = self::int($el['#rows'] ?? 5);
        break;

      case 'select':
        // The select widget's default value is a list, also for one value.
        $value = $el['#value'] ?? '';
        $field['value'] = self::string(is_array($value) ? reset($value) : $value);
        $options = [];
        foreach (is_array($el['#options'] ?? NULL) ? $el['#options'] : [] as $value => $label) {
          if (is_array($label)) {
            throw new \LogicException(sprintf(
              'The select "%s" has option groups, which the form island does not support.',
              $field['name'],
            ));
          }
          $options[] = ['value' => (string) $value, 'label' => self::string($label)];
        }
        $field['options'] = $options;
        break;

      case 'checkbox':
        $field['value'] = !empty($el['#checked']);
        $field['returnValue'] = self::string($el['#return_value'] ?? '1');
        break;

      case 'tags':
        $field['autocompleteUrl'] = Url::fromRoute(
          self::string($el['#autocomplete_route_name'] ?? ''),
          is_array($el['#autocomplete_route_parameters'] ?? NULL) ? $el['#autocomplete_route_parameters'] : [],
        )->toString();
        break;
    }
    return $field;
  }

  /**
   * Casts a numeric element property to an integer.
   */
  private static function int(mixed $value): int {
    return is_numeric($value) ? (int) $value : 0;
  }

  /**
   * Casts a label, description or value to a string (never markup).
   */
  private static function string(mixed $value): string {
    return is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';
  }

}
