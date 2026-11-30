/**
 * Rider onboarding Phase A: the plate and vehicle rules the page checks as the
 * rider types. A mirror of App\Support\RiderVehicleRules (the server decides;
 * these only give instant feedback). Keep both in step — the same cases are
 * tested on both sides (RiderVehicleOnboardingTest, vehicle-rules.test.ts).
 *
 * Plates (R1): normalised (upper case, spaces and dashes removed) and refused
 * only when clearly invalid. A plate that matches no listed format is accepted
 * and flagged for the Tourism Office, never refused. A well-formed plate does
 * not prove the vehicle is registered.
 */

export const MOTORIZED = ['motorcycle', 'tricycle', 'car', 'van']
export const OTHER_BRAND = 'Other'
export const PLATE_MIN = 4
export const PLATE_MAX = 8

/** Recognised plate patterns (labels only; nothing is refused for not matching). */
export const PLATE_FORMATS: Record<string, RegExp> = {
  // Official: LTO Memorandum Circular No. 2020-2218 motorcycle series (example 123AAA).
  mc_2020_series: /^\d{3}[A-Z]{3}$/,
  // Secondary source (not confirmed against an LTO issuance).
  letters3_digits4: /^[A-Z]{3}\d{4}$/,
  letters3_digits3: /^[A-Z]{3}\d{3}$/,
}

export const isMotorized = (vehicle?: string | null) => !!vehicle && MOTORIZED.includes(vehicle)

export const needsEngineCc = (vehicle?: string | null, fuel?: string | null) => isMotorized(vehicle) && fuel !== 'electric'

/** Upper case, spaces and dashes removed: how the plate is compared, stored and shown. */
export const plateKey = (plate: string) => plate.trim().replace(/[\s-]+/g, '').toUpperCase()

export function plateProblem(plate: string): string | null {
  const raw = plate.trim()
  if (!raw) return 'Enter the plate number.'
  if (!/^[A-Za-z0-9\s-]+$/.test(raw)) return 'Use letters, numbers, spaces or dashes only.'
  const key = plateKey(raw)
  if (key.length < PLATE_MIN || key.length > PLATE_MAX) return `A plate number has ${PLATE_MIN} to ${PLATE_MAX} letters and numbers. Check that it is complete.`
  if (!/\d/.test(key)) return 'A plate number includes numbers. Check that it is complete.'
  return null
}

/** The recognised format key, or null (accepted, flagged for the Tourism Office). */
export function plateFormat(plate: string): string | null {
  const key = plateKey(plate)
  return Object.entries(PLATE_FORMATS).find(([, re]) => re.test(key))?.[0] ?? null
}

/** R2 (revised): the temporary plate's MV File Number or conduction sticker number (never a plate). */
export function temporaryIdProblem(type: string, value: string): string | null {
  if (type === 'mv_file') return mvFileProblem(value)
  const raw = value.trim()
  if (!raw) return 'Enter the conduction sticker number.'
  if (!/^[A-Za-z0-9\s-]+$/.test(raw)) return 'Use letters, numbers, spaces or dashes only.'
  const key = raw.replace(/[\s-]+/g, '').toUpperCase()
  if (key.length < 4 || key.length > 12 || !/\d/.test(key)) return 'The conduction sticker number looks incomplete. Copy it exactly from the sticker or your documents.'
  return null
}

/** MV File Number: digits (dashes allowed while typing). */
export function mvFileProblem(value: string): string | null {
  const raw = value.trim()
  if (!raw) return 'Enter the MV File Number from your vehicle documents.'
  if (!/^[0-9\s-]+$/.test(raw)) return 'The MV File Number has numbers only (dashes allowed).'
  const digits = raw.replace(/\D/g, '')
  if (digits.length < 8 || digits.length > 20) return 'The MV File Number looks incomplete. Copy it exactly from your documents.'
  return null
}
