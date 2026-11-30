/**
 * Philippine address helpers for the shared sign-up address form
 * (business owner and rider).
 *
 * The full address is always built in one order, skipping empty parts:
 * House No., Street/Sitio/Purok, Barangay, Municipality, Province, ZIP, Philippines.
 * Only "House No., Street/Sitio/Purok" is stored in house_no_street; the
 * barangay, municipality and province are their own fields and never copied in.
 */

export interface AddressMunicipality {
  id: number
  name: string
  province?: string | null
  barangays?: { id: number; name: string }[]
}

export const COUNTRY = 'Philippines'

/** PhilPost ZIP codes are four digits. Typed by hand: no verified ZIP list yet. */
export const ZIP_PATTERN = /^\d{4}$/
export const ZIP_MESSAGE = 'Enter a 4-digit ZIP code'
export const STREET_MESSAGE = 'Street, sitio or purok is required'

/** Provinces that have municipalities in the database, A–Z. */
export function provincesOf(municipalities: AddressMunicipality[]): string[] {
  return [...new Set(municipalities.map((m) => (m.province ?? '').trim()).filter(Boolean))]
    .sort((a, b) => a.localeCompare(b))
}

/** The municipalities of one province, as listed. */
export function municipalitiesIn(municipalities: AddressMunicipality[], province: string): AddressMunicipality[] {
  if (!province) return []
  return municipalities.filter((m) => (m.province ?? '').trim() === province)
}

/** What goes in house_no_street: "House No., Street/Sitio/Purok". */
export function joinStreet(houseNumber?: string | null, street?: string | null): string {
  return [houseNumber, street].map((part) => (part ?? '').trim()).filter(Boolean).join(', ')
}

export interface AddressParts {
  houseNumber?: string | null
  street?: string | null
  barangay?: string | null
  municipality?: string | null
  province?: string | null
  zip?: string | null
}

/**
 * The complete address for display. A part already present in the street
 * (older saved addresses had "Barangay, Town, Province, …" typed into it) is
 * not repeated.
 */
export function formatPhAddress(parts: AddressParts): string {
  const street = joinStreet(parts.houseNumber, parts.street)
  const inStreet = new Set(street.split(',').map((s) => s.trim().toLowerCase()).filter(Boolean))
  const locality = [parts.barangay, parts.municipality, parts.province, parts.zip]
    .map((part) => (part ?? '').trim())
    .filter((part) => part && !inStreet.has(part.toLowerCase()))

  return [street, ...locality, COUNTRY].filter(Boolean).join(', ')
}
