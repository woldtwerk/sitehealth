import { z } from 'zod'

/**
 * Pure helpers of the entity-form island: the props contract of
 * sitehealth:entity-form, the Zod schema built from it, and Drupal's Tags
 * string format (Drupal\Component\Utility\Tags).
 */

export interface FieldBase {
  name: string
  id: string
  label: string
  description: string
  required: boolean
  value: unknown
  errors: string | null
}

export interface TextField extends FieldBase {
  kind: 'text' | 'url' | 'textarea'
  value: string
  maxLength?: number | null
  rows?: number
}

export interface NumberField extends FieldBase {
  kind: 'number'
  value: string
  min?: number | null
  max?: number | null
  step?: number | string | null
}

export interface SelectField extends FieldBase {
  kind: 'select'
  value: string
  options: { value: string, label: string }[]
}

export interface CheckboxField extends FieldBase {
  kind: 'checkbox'
  value: boolean
  returnValue: string
}

export interface TagsField extends FieldBase {
  kind: 'tags'
  value: string
  autocompleteUrl: string
}

export type Field = TextField | NumberField | SelectField | CheckboxField | TagsField

export interface Labels {
  required: string
  tooLong: string
  invalidUrl: string
  range: string
  saving: string
  noResults: string
  remove: string
}

/** Replaces the `@name` placeholders of a Drupal t() string. */
export function fillLabel(template: string, vars: Record<string, string | number>): string {
  return template.replace(/@\w+/g, token => (token in vars ? String(vars[token]) : token))
}

function isHttpUrl(value: string): boolean {
  try {
    const { protocol } = new URL(value)
    return protocol === 'http:' || protocol === 'https:'
  }
  catch {
    return false
  }
}

function fieldSchema(field: Field, labels: Labels): z.ZodType {
  const required = fillLabel(labels.required, { '@label': field.label })
  switch (field.kind) {
    case 'checkbox':
      return field.required
        ? z.boolean().refine(value => value, required)
        : z.boolean()
    case 'number': {
      const range = fillLabel(labels.range, {
        '@label': field.label,
        '@min': field.min ?? '',
        '@max': field.max ?? '',
      })
      let number = z.coerce.number<string>(range)
      if (field.min != null) {
        number = number.min(field.min, range)
      }
      if (field.max != null) {
        number = number.max(field.max, range)
      }
      const filled = z.string().trim().min(1, required).pipe(number)
      return field.required
        ? filled
        : z.preprocess(value => (value === '' ? undefined : value), filled.optional())
    }
    case 'url': {
      const url = z.string().trim().max(field.maxLength ?? Infinity, fillLabel(labels.tooLong, {
        '@label': field.label,
        '@max': field.maxLength ?? '',
      })).refine(value => value === '' || isHttpUrl(value), labels.invalidUrl)
      return field.required ? url.refine(value => value !== '', required) : url
    }
    case 'text':
    case 'textarea': {
      let text = z.string()
      if (field.maxLength != null) {
        text = text.max(field.maxLength, fillLabel(labels.tooLong, {
          '@label': field.label,
          '@max': field.maxLength,
        }))
      }
      return field.required ? text.refine(value => value.trim() !== '', required) : text
    }
    default:
      return field.required ? z.string().min(1, required) : z.string()
  }
}

/** One Zod object, keyed by field id. */
export function buildSchema(fields: Field[], labels: Labels) {
  return z.object(Object.fromEntries(fields.map(field => [field.id, fieldSchema(field, labels)])))
}

/** Splits a Drupal tags string; quoted items may contain commas and `""`. */
export function parseTags(value: string): string[] {
  const items: string[] = []
  let i = 0
  while (i < value.length) {
    while (value[i] === ' ') {
      i++
    }
    let item = ''
    if (value[i] === '"') {
      i++
      while (i < value.length) {
        if (value[i] === '"') {
          if (value[i + 1] === '"') {
            item += '"'
            i += 2
            continue
          }
          i++
          break
        }
        item += value[i++]
      }
      while (i < value.length && value[i] !== ',') {
        i++
      }
    }
    else {
      const end = value.indexOf(',', i)
      const stop = end === -1 ? value.length : end
      item = value.slice(i, stop).trim()
      i = stop
    }
    i++
    if (item !== '' && !items.includes(item)) {
      items.push(item)
    }
  }
  return items
}

export function joinTags(items: string[]): string {
  return items
    .map(item => (/[,"]/.test(item) ? `"${item.replaceAll('"', '""')}"` : item))
    .join(', ')
}
