import type { LookupOptions as DnsLookupOptions, LookupAddress } from 'node:dns'
import { lookup as dnsLookup } from 'node:dns'
import { BlockList, isIP } from 'node:net'

export type { LookupAddress }

// The ranges below are ported from BLOCKED_V4/BLOCKED_V6 in
// web/modules/custom/sitehealth_core/src/Favicon/FaviconFetcher.php. Unlike the
// PHP guard, the worker deliberately allows only IPv6 global unicast
// (2000::/3) after handling embedded IPv4: PHP's filter_var() accepts more of
// the exotic transitional ranges than we want to connect to.
const BLOCKED_V4 = [
  '0.0.0.0/8',
  '10.0.0.0/8',
  '100.64.0.0/10',
  '127.0.0.0/8',
  '169.254.0.0/16',
  '172.16.0.0/12',
  '192.0.0.0/24',
  '192.0.2.0/24',
  '192.168.0.0/16',
  '198.18.0.0/15',
  '198.51.100.0/24',
  '203.0.113.0/24',
  '224.0.0.0/4',
  '240.0.0.0/4',
]
const BLOCKED_V6 = [
  '::/128',
  '::1/128',
  '100::/64',
  '2001::/32',
  '2001:db8::/32',
  'fc00::/7',
  'fe80::/10',
  'ff00::/8',
]

const blocked = new BlockList()
for (const cidr of BLOCKED_V4) {
  const [address, prefix] = cidr.split('/')
  blocked.addSubnet(address, Number(prefix), 'ipv4')
}
for (const cidr of BLOCKED_V6) {
  const [address, prefix] = cidr.split('/')
  blocked.addSubnet(address, Number(prefix), 'ipv6')
}
const globalV6 = new BlockList()
globalV6.addSubnet('2000::', 3, 'ipv6')

/** URL.hostname keeps the brackets of an IPv6 literal; DNS names have none. */
export function bareHost(hostname: string): string {
  return hostname.startsWith('[') && hostname.endsWith(']') ? hostname.slice(1, -1) : hostname
}

function expand(part: string): number[] {
  const groups: number[] = []
  if (part === '') {
    return groups
  }
  for (const segment of part.split(':')) {
    if (segment.includes('.')) {
      // Dotted-quad notation in an IPv6 literal, e.g. ::ffff:8.8.8.8.
      const octets = segment.split('.').map(Number)
      groups.push((octets[0] << 8) | octets[1], (octets[2] << 8) | octets[3])
    }
    else {
      groups.push(Number.parseInt(segment, 16))
    }
  }
  return groups
}

function groups(address: string): number[] {
  const [head = '', tail = ''] = address.split('::')
  const first = expand(head)
  const last = expand(tail)
  const missing = 8 - first.length - last.length
  const padding: number[] = []
  for (let index = 0; index < missing; index++) {
    padding.push(0)
  }
  return [...first, ...padding, ...last]
}

/** IPv4-mapped, NAT64 and 6to4 addresses are judged by their embedded IPv4. */
function embeddedV4(address: string): string | null {
  const parts = groups(address)
  const text = (hi: number, lo: number): string =>
    `${(hi >> 8) & 255}.${hi & 255}.${(lo >> 8) & 255}.${lo & 255}`
  if (parts.slice(0, 5).every(part => part === 0) && parts[5] === 0xFFFF) {
    return text(parts[6], parts[7])
  }
  if (parts[0] === 0x64 && parts[1] === 0xFF9B && parts.slice(2, 6).every(part => part === 0)) {
    return text(parts[6], parts[7])
  }
  if (parts[0] === 0x2002) {
    return text(parts[1], parts[2])
  }
  return null
}

export function isBlockedAddress(address: string): boolean {
  const family = isIP(address)
  if (family !== 4 && family !== 6) {
    return true
  }
  if (family === 6) {
    const embedded = embeddedV4(address)
    if (embedded !== null) {
      return isBlockedAddress(embedded)
    }
    if (!globalV6.check(address, 'ipv6')) {
      return true
    }
  }
  return blocked.check(address, family === 4 ? 'ipv4' : 'ipv6')
}

export type Resolver = (
  hostname: string,
  callback: (error: Error | null, addresses: LookupAddress[]) => void,
) => void

const systemResolver: Resolver = (hostname, callback) => {
  dnsLookup(hostname, { all: true }, (error, addresses) => callback(error, addresses))
}

type LookupCallback = (error: Error | null, address: string | LookupAddress[], family?: number) => void
type LookupOptions = number | DnsLookupOptions

/** DNS hook of the undici Agent: rejects a connection before it is made. */
export function makeLookup(allowedHosts: ReadonlySet<string>, resolver: Resolver = systemResolver) {
  return (hostname: string, options: LookupOptions, callback: LookupCallback): void => {
    const all = typeof options === 'object' && options.all === true
    resolver(hostname, (error, addresses) => {
      if (error !== null) {
        callback(error, '')
        return
      }
      if (!allowedHosts.has(bareHost(hostname).toLowerCase())
        && (addresses.length === 0 || addresses.some(entry => isBlockedAddress(entry.address)))) {
        callback(new Error(`Blocked address for ${hostname}`), '')
        return
      }
      if (all) {
        callback(null, addresses)
      }
      else {
        callback(null, addresses[0].address, addresses[0].family)
      }
    })
  }
}
