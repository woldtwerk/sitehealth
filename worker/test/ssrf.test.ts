import type { LookupAddress } from '../src/ssrf.ts'
import { describe, expect, it } from 'vitest'
import { isBlockedAddress, makeLookup } from '../src/ssrf.ts'

describe('address ranges (ported from FaviconFetcher.php)', () => {
  it('blocks private and reserved IPv4', () => {
    for (const address of ['0.1.2.3', '10.0.0.1', '100.64.0.1', '127.0.0.1', '169.254.169.254', '172.16.0.1', '192.0.0.1', '192.0.2.1', '192.168.1.1', '198.18.0.1', '198.51.100.1', '203.0.113.1', '224.0.0.1', '240.0.0.1', 'not-an-ip']) {
      expect(isBlockedAddress(address), address).toBe(true)
    }
    for (const address of ['8.8.8.8', '93.184.216.34']) {
      expect(isBlockedAddress(address), address).toBe(false)
    }
  })

  it('blocks private IPv6 and judges embedded IPv4', () => {
    for (const address of ['::1', '100::1', '2001::1', '2001:db8::1', 'fc00::1', 'fe80::1', 'ff00::1', '::ffff:127.0.0.1', '::ffff:10.0.0.1', '64:ff9b::7f00:1', '2002:7f00:1::']) {
      expect(isBlockedAddress(address), address).toBe(true)
    }
    for (const address of ['2606:4700:4700::1111', '::ffff:8.8.8.8', '2002:0808:0808::']) {
      expect(isBlockedAddress(address), address).toBe(false)
    }
  })

  it('allows only IPv6 global unicast beyond the listed ranges', () => {
    // The worker is deliberately stricter than FaviconFetcher.php here.
    for (const address of ['::127.0.0.1', '::7f00:1', 'fec0::1', '64:ff9b:1::7f00:1', '::ffff:0:7f00:1', '64:ff9b::127.0.0.1', '::ffff:8.8.8.8:1']) {
      expect(isBlockedAddress(address), address).toBe(true)
    }
    for (const address of ['2001:4860:4860::8888', '2606:4700:4700::1111']) {
      expect(isBlockedAddress(address), address).toBe(false)
    }
  })

  it('parses dotted-quad embedded IPv4 into the right groups', () => {
    expect(isBlockedAddress('::ffff:8.8.8.8')).toBe(false)
    expect(isBlockedAddress('64:ff9b::8.8.8.8')).toBe(false)
    expect(isBlockedAddress('::ffff:127.0.0.1')).toBe(true)
    expect(isBlockedAddress('64:ff9b::127.0.0.1')).toBe(true)
  })
})

describe('agent DNS lookup', () => {
  const addresses: LookupAddress[] = [{ address: '127.0.0.1', family: 4 }]
  const resolver = (_hostname: string, callback: (error: Error | null, found: LookupAddress[]) => void) =>
    callback(null, addresses)

  it('rejects a blocked resolution before connecting', () => {
    const lookup = makeLookup(new Set(), resolver)
    const captured: { error: Error | null } = { error: null }
    lookup('example.com', { all: false }, (failure) => {
      captured.error = failure
    })
    expect(captured.error?.message).toContain('Blocked address')
  })

  it('passes through allow-listed hosts and honours all:true', () => {
    const lookup = makeLookup(new Set(['example.com']), resolver)
    let single: string | LookupAddress[] | undefined
    let all: string | LookupAddress[] | undefined
    lookup('example.com', { all: false }, (_error, address) => {
      single = address
    })
    lookup('example.com', { all: true }, (_error, address) => {
      all = address
    })
    expect(single).toBe('127.0.0.1')
    expect(all).toEqual(addresses)
  })
})
