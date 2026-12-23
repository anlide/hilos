// The site's own address for the absolute URLs a build writes: robots.txt,
// sitemap.xml, canonical and Open Graph links. It is the first entry of
// HILOS_ORIGINS, the list the server reads too, and the list is judged here by
// the server's rules (framework/backend/Environment/InstallationOrigins.php):
// a value the daemon would refuse to start with under the same `APP_ENV` stops
// the build as well. Both readers answer to
// framework/tests/Fixtures/installation-origins.json.
//
// The reference keeps this file compiling in a consumer that has no @types/node
// and reads the package from source through the `development` condition.

// eslint-disable-next-line @typescript-eslint/triple-slash-reference -- an ambient declaration file has no exports to import
/// <reference path="./node-runtime.d.ts" />

import process from 'node:process'

/** The environment variable holding the ordered list of public origins. */
const ORIGINS_ENV = 'HILOS_ORIGINS'

/** The environments that refuse http, each with every name `APP_ENV` gives it. */
const PRODUCTION_LIKE_ENVS: Record<string, readonly string[]> = {
  prod: ['prod', 'production', 'live', 'pro'],
  staging: ['staging', 'stage', 'stg'],
}

/** ASCII whitespace or a control character: all but the printable and non-ASCII. */
const FORBIDDEN_CHARACTER = /[^!-~\u0080-\uffff]/

const FORBIDDEN_AUTHORITY_CHARACTER = /[@/?#\\]/

/** A bracketed or bare host, then an optional port. */
const AUTHORITY = /^(\[[^\]]*\]|[^:[\]]*)(?::([^:[\]]*))?$/

const PORT = /^[1-9][0-9]{0,4}$/
const MAX_PORT = 65535

const DNS_HOST =
  /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/
const MAX_DNS_HOST_LENGTH = 253

/** A host of digits and dots is an IPv4 address or a mistake, never a DNS name. */
const NUMERIC_HOST = /^[0-9.]+$/

const IPV4_OCTET = '(?:25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])'
const IPV4 = new RegExp(`^(?:${IPV4_OCTET}\\.){3}${IPV4_OCTET}$`)

const IPV6_GROUP = /^[0-9a-f]{1,4}$/
const IPV6_GROUP_COUNT = 8

/** Build the refusal in the server's words. */
function invalid(problem: string, fragment: string): Error {
  return new Error(
    `Environment variable '${ORIGINS_ENV}' has ${problem} in '${fragment}'`,
  )
}

/** Read the groups written on one side of an IPv6 `::`, an IPv4 tail as two. */
function readIpv6Groups(side: string): number[] {
  return side.split(':').flatMap((part) => {
    if (IPV4.test(part)) {
      const [a, b, c, d] = part.split('.').map(Number)
      return [a * 256 + b, c * 256 + d]
    }
    return IPV6_GROUP.test(part) ? [Number.parseInt(part, 16)] : []
  })
}

/**
 * Spell eight IPv6 groups the way the server's `inet_ntop` does: the first of
 * the longest zero runs becomes `::`, and an address that is only an IPv4 one,
 * plain or mapped, keeps its dotted tail.
 */
function formatIpv6(groups: readonly number[]): string {
  let start = -1
  let length = 1
  for (let from = 0; from < IPV6_GROUP_COUNT; from++) {
    let to = from
    while (groups[to] === 0) to++
    if (to - from > length) {
      start = from
      length = to - from
    }
  }

  const written = groups.map((group) => group.toString(16))
  if (start === -1) return written.join(':')

  const tail = written.slice(start + length)
  if (start === 0 && (length === 6 || (length === 5 && groups[5] === 0xffff))) {
    const octets = groups.slice(6).flatMap((group) => [group >> 8, group & 255])
    tail.splice(-2, 2, octets.join('.'))
  }
  return `${written.slice(0, start).join(':')}::${tail.join(':')}`
}

/**
 * Whether an IPv6 literal is spelled canonically. The comparison is the check:
 * whatever the reading skipped as unreadable is missing from the spelling.
 */
function isCanonicalIpv6(literal: string): boolean {
  const [head, tail] = literal.split('::').map(readIpv6Groups)
  const groups =
    tail === undefined
      ? head
      : [
          ...head,
          ...Array.from(
            { length: IPV6_GROUP_COUNT - head.length - tail.length },
            () => 0,
          ),
          ...tail,
        ]
  return groups.length === IPV6_GROUP_COUNT && formatIpv6(groups) === literal
}

/** Whether a host is a lowercase DNS name or a canonical IPv4 or `[IPv6]` address. */
function isValidHost(host: string): boolean {
  if (host.startsWith('[')) return isCanonicalIpv6(host.slice(1, -1))
  if (NUMERIC_HOST.test(host)) return IPV4.test(host)
  return host.length <= MAX_DNS_HOST_LENGTH && DNS_HOST.test(host)
}

/** The production-like environment `APP_ENV` names, or undefined for any other. */
function productionLikeEnv(appEnv = ''): string | undefined {
  const name = appEnv.trim().toLowerCase()
  return Object.keys(PRODUCTION_LIKE_ENVS).find((env) =>
    PRODUCTION_LIKE_ENVS[env].includes(name),
  )
}

/** Validate one entry of the list and return its canonical origin. */
function parseEntry(entry: string, productionLike: string | undefined): string {
  if (FORBIDDEN_CHARACTER.test(entry)) {
    throw invalid('whitespace or control characters', entry)
  }

  const schemeEnd = entry.indexOf('://')
  if (schemeEnd === -1) throw invalid('a missing scheme', entry)

  const scheme = entry.slice(0, schemeEnd)
  if (scheme !== 'http' && scheme !== 'https') {
    throw invalid('an unsupported or non-lowercase scheme', entry)
  }
  if (scheme === 'http' && productionLike !== undefined) {
    throw invalid(`an http origin under APP_ENV=${productionLike}`, entry)
  }

  const authority = entry.slice(schemeEnd + '://'.length)
  if (authority === '') throw invalid('a missing host', entry)
  if (FORBIDDEN_AUTHORITY_CHARACTER.test(authority)) {
    throw invalid(
      'disallowed userinfo, path, query, or fragment characters',
      entry,
    )
  }

  const parts = AUTHORITY.exec(authority)
  if (parts === null) throw invalid('a malformed host or port', entry)

  const host = parts[1]
  const port: string | undefined = parts[2]
  if (!isValidHost(host)) {
    throw invalid('a non-lowercase or invalid host', entry)
  }
  if (port === undefined) return `${scheme}://${host}`
  if (!PORT.test(port) || Number(port) > MAX_PORT) {
    throw invalid('an invalid port', entry)
  }

  const defaultPort = scheme === 'http' ? '80' : '443'
  return port === defaultPort
    ? `${scheme}://${host}`
    : `${scheme}://${host}:${port}`
}

/**
 * Resolve the site's own origin: the first entry of `HILOS_ORIGINS`. Every entry
 * is validated, and a missing, empty or malformed list throws.
 *
 * @param env The environment to read; defaults to `process.env`.
 */
export function resolveSiteOrigin(
  env: Record<string, string | undefined> = process.env,
): string {
  const rawOrigins = env[ORIGINS_ENV] ?? ''
  if (rawOrigins === '') throw invalid('an empty value', rawOrigins)

  const productionLike = productionLikeEnv(env.APP_ENV)
  const origins = rawOrigins.split(',').map((entry) => {
    if (entry === '') throw invalid('an empty entry', rawOrigins)
    return parseEntry(entry, productionLike)
  })
  return origins[0]
}
