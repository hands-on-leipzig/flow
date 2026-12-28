import {validateAndNormalizeMobile} from '@/utils/mobileNumber'

export type VolunteerImportRow = {
  first_name: string
  last_name: string
  email: string | null
  mobile: string | null
  organization: string | null
}

/** Preview row: mobile is already normalized. Invalid values stay visible, with the reason in the *_error field. */
export type VolunteerImportPreviewRow = VolunteerImportRow & {
  /** The pasted line, so rejected rows can stay in the text field. */
  source: string
  name_error: string | null
  email_error: string | null
  mobile_error: string | null
  server_error: string | null
  /** Set when the person seems to exist already. Such rows are left out unless create_anyway is set. */
  duplicate: string | null
  create_anyway: boolean
}

const MAX_NAME_LENGTH = 100

const HEADER_HINTS = new Set([
  'first_name',
  'last_name',
  'email',
  'e-mail',
  'mobile',
  'organization',
  'updated_at',
  'vorname',
  'nachname',
  'mobil',
  'organisation',
  'letzte änderung',
  'zuordnung 1 programm',
  'zuordnung 1 rolle',
  't-shirt schnitt',
  't-shirt größe',
  'essen',
  'vorabendtreffen',
  'bemerkungen',
  // legacy export headers (ignored if present as header row)
  'nickname',
  'spitzname',
])

function splitLine(line: string): string[] {
  if (line.includes('\t')) {
    return line.split('\t').map((part) => part.trim())
  }
  if (line.includes(';')) {
    return line.split(';').map((part) => part.trim())
  }
  return line.split(',').map((part) => part.trim())
}

/** Only the name columns count: "Essen" can also be a city in the organization column. */
function looksLikeHeader(parts: string[]): boolean {
  return parts.slice(0, 2).some((part) => HEADER_HINTS.has(part.toLowerCase()))
}

function isEmail(value: string): boolean {
  return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)
}

/** Same normalization as the backend, so the preview already shows the stored number. */
function normalizeImportMobile(value: string | undefined, country?: string | null): {mobile: string | null; mobile_error: string | null} {
  const trimmed = (value ?? '').trim()
  const result = validateAndNormalizeMobile(trimmed, country)
  if (!result.ok) return {mobile: trimmed, mobile_error: result.error}
  return {mobile: result.normalized, mobile_error: null}
}

function normalizeImportOrganization(value: string | undefined): string | null {
  const trimmed = (value ?? '').trim()
  return trimmed === '' ? null : trimmed
}

function nameError(value: string, label: string): string | null {
  if (!value) return `${label} fehlt.`
  if (value.length > MAX_NAME_LENGTH) return `${label} ist zu lang (maximal ${MAX_NAME_LENGTH} Zeichen).`
  return null
}

function parseParts(source: string, parts: string[], country?: string | null): VolunteerImportPreviewRow {
  const cleaned = parts.map((part) => part.trim())
  const first_name = cleaned[0] ?? ''
  const last_name = cleaned[1] ?? ''
  const email = cleaned[2] || null

  return {
    source,
    first_name,
    last_name,
    email,
    ...normalizeImportMobile(cleaned[3], country),
    organization: normalizeImportOrganization(cleaned.slice(4).join(' ')),
    name_error: nameError(first_name, 'Vorname') ?? nameError(last_name, 'Nachname'),
    email_error: email && !isEmail(email) ? 'E-Mail-Adresse ist ungültig.' : null,
    server_error: null,
    duplicate: null,
    create_anyway: false,
  }
}

export function importRowError(row: VolunteerImportPreviewRow): string | null {
  return row.name_error ?? row.email_error ?? row.mobile_error ?? row.server_error
}

export function parseVolunteerPeopleImportText(
  text: string,
  country?: string | null,
): VolunteerImportPreviewRow[] {
  const lines = text.trim().split(/\r?\n/).filter((line) => line.trim())
  if (!lines.length) return []

  const rows: VolunteerImportPreviewRow[] = []
  let startIndex = 0
  const firstParts = splitLine(lines[0])
  if (looksLikeHeader(firstParts)) {
    startIndex = 1
  }

  for (let i = startIndex; i < lines.length; i++) {
    const parts = splitLine(lines[i])
    if (!parts.some((part) => part.trim())) continue
    rows.push(parseParts(lines[i], parts, country))
  }

  return rows
}
