import type { Field, Labels } from './entity-form'
import { expect, test } from 'vite-plus/test'
import { buildSchema, fillLabel, joinTags, parseTags } from './entity-form'

const labels: Labels = {
  required: '@label is required.',
  tooLong: '@label can have at most @max characters.',
  invalidUrl: 'Enter a valid http or https URL.',
  range: '@label must be between @min and @max.',
  saving: 'Saving…',
  noResults: 'No matches',
  remove: 'Remove @label',
}

const base = { description: '', errors: null }
const fields: Field[] = [
  { ...base, kind: 'text', name: 'name[0][value]', id: 'name', label: 'Name', required: true, value: '', maxLength: 5 },
  { ...base, kind: 'url', name: 'url', id: 'url', label: 'URL', required: true, value: '' },
  { ...base, kind: 'number', name: 'limit', id: 'limit', label: 'Limit', required: false, value: '', min: 1, max: 10 },
  { ...base, kind: 'checkbox', name: 'terms', id: 'terms', label: 'Terms', required: true, value: false, returnValue: '1' },
  { ...base, kind: 'select', name: 'schedule', id: 'schedule', label: 'Schedule', required: true, value: 'none', options: [] },
  { ...base, kind: 'tags', name: 'members', id: 'members', label: 'Members', required: false, value: '', autocompleteUrl: '/x' },
]
const schema = buildSchema(fields, labels)
const valid = { name: 'abc', url: 'https://example.com', limit: '5', terms: true, schedule: 'none', members: '' }

function messages(input: Record<string, unknown>): Record<string, string> {
  const result = schema.safeParse(input)
  if (result.success) {
    return {}
  }
  return Object.fromEntries(result.error.issues.map(issue => [String(issue.path[0]), issue.message]))
}

test('accepts valid input and coerces numbers', () => {
  const result = schema.safeParse(valid)
  expect(result.success).toBe(true)
  expect(result.data?.limit).toBe(5)
})

test('required text, url, checkbox and select', () => {
  expect(messages({ ...valid, name: ' ', url: '', terms: false, schedule: '' })).toEqual({
    name: 'Name is required.',
    url: 'URL is required.',
    terms: 'Terms is required.',
    schedule: 'Schedule is required.',
  })
})

test('max length', () => {
  expect(messages({ ...valid, name: 'abcdef' }).name).toBe('Name can have at most 5 characters.')
})

test('urls are http or https only', () => {
  expect(messages({ ...valid, url: 'ftp://example.com' }).url).toBe('Enter a valid http or https URL.')
  expect(messages({ ...valid, url: 'example.com' }).url).toBe('Enter a valid http or https URL.')
  expect(messages({ ...valid, url: 'http://example.com' })).toEqual({})
})

test('number range and optional empty value', () => {
  expect(messages({ ...valid, limit: '0' }).limit).toBe('Limit must be between 1 and 10.')
  expect(messages({ ...valid, limit: '11' }).limit).toBe('Limit must be between 1 and 10.')
  expect(messages({ ...valid, limit: 'abc' }).limit).toBe('Limit must be between 1 and 10.')
  expect(messages({ ...valid, limit: '' })).toEqual({})
})

test('tags round trip', () => {
  for (const items of [[], ['Alice (3)'], ['Alice (3)', 'Bob (4)'], ['Doe, John (5)'], ['Say "hi" (6)'], ['A, "B" (7)', 'C (8)']]) {
    expect(parseTags(joinTags(items))).toEqual(items)
  }
  expect(joinTags(['Alice (3)', 'Doe, John (5)'])).toBe('Alice (3), "Doe, John (5)"')
  expect(joinTags(['Say "hi"'])).toBe('"Say ""hi"""')
  expect(parseTags('')).toEqual([])
  expect(parseTags(' Alice (3) ,, "Doe, John (5)" , Alice (3)')).toEqual(['Alice (3)', 'Doe, John (5)'])
})

test('fillLabel', () => {
  expect(fillLabel('@label has @max', { '@label': 'Name', '@max': 5 })).toBe('Name has 5')
  expect(fillLabel('@other stays', { '@label': 'x' })).toBe('@other stays')
})
