import { describe, expect, it } from 'vitest'
import { hostKey, shortError } from '../src/urls.ts'

describe('hostKey', () => {
  it('treats default ports of both schemes as the same host', () => {
    expect(hostKey(new URL('http://example.test/'))).toBe(hostKey(new URL('https://example.test/')))
    expect(hostKey(new URL('http://example.test:80/'))).toBe(hostKey(new URL('https://example.test/')))
  })

  it('keeps explicit non-default ports distinct', () => {
    expect(hostKey(new URL('http://example.test:8080/'))).not.toBe(hostKey(new URL('https://example.test/')))
    expect(hostKey(new URL('http://example.test:8080/'))).not.toBe(hostKey(new URL('https://example.test:8443/')))
    expect(hostKey(new URL('http://example.test:8080/'))).toBe(hostKey(new URL('https://example.test:8080/')))
  })
})

describe('shortError', () => {
  it('uses the cause of undici fetch errors', () => {
    const failure = Object.assign(new Error('fetch failed'), { cause: new Error('connect ECONNREFUSED 127.0.0.1:9') })
    expect(shortError(failure)).toBe('connect ECONNREFUSED 127.0.0.1:9')
  })

  it('falls back to the error message', () => {
    expect(shortError(new Error('Blocked address'))).toBe('Blocked address')
  })
})
