import type { UseFormRegisterReturn } from 'react-hook-form'

/**
 * Sign-up rules shared by the tourist, business owner and rider forms. They
 * mirror the server (RegisterRequest), which enforces them again.
 */

/** Youngest allowed age per role. */
export const MINIMUM_AGE = { tourist: 13, business_owner: 18, rider: 18 } as const

function isoDate(date: Date): string {
  const month = String(date.getMonth() + 1).padStart(2, '0')
  const day = String(date.getDate()).padStart(2, '0')
  return `${date.getFullYear()}-${month}-${day}`
}

/** The latest birthdate (YYYY-MM-DD) of someone who is `years` old today; use it as the date input's max. */
export function latestBirthdate(years: number, today: Date = new Date()): string {
  const cutoff = new Date(today.getFullYear() - years, today.getMonth(), today.getDate())
  // 29 February with no leap day that year rolls to 1 March: step back a day.
  if (cutoff.getMonth() !== today.getMonth()) cutoff.setDate(0)
  return isoDate(cutoff)
}

/** Why a birthdate is not allowed for this minimum age, or null when it is. */
export function birthdateProblem(value: string, minimumAge: number, today: Date = new Date()): string | null {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(value) || Number.isNaN(new Date(value).getTime())) return 'Enter a valid birthdate'
  if (value > isoDate(today)) return 'Birthdate cannot be in the future'
  if (value > latestBirthdate(minimumAge, today)) return `You must be at least ${minimumAge} years old to register`
  return null
}

/** The stored form of a Philippine mobile number. */
export const PH_MOBILE_PATTERN = /^09\d{9}$/

export const PH_MOBILE_MESSAGE = 'Enter a valid Philippine mobile number (09XXXXXXXXX or +639XXXXXXXXX)'

/**
 * 09XXXXXXXXX for a valid number typed as 09…, +639… or 9… (spaces, dashes,
 * dots and brackets ignored); anything else is returned without separators so
 * it fails PH_MOBILE_PATTERN.
 */
export function normalizePhMobile(value: string): string {
  const compact = value.trim().replace(/[\s\-.()]/g, '')
  if (/^\+639\d{9}$/.test(compact)) return `0${compact.slice(3)}`
  if (/^9\d{9}$/.test(compact)) return `0${compact}`
  return compact
}

export function isPhMobile(value: string): boolean {
  return PH_MOBILE_PATTERN.test(normalizePhMobile(value))
}

/** Letters (including ñ and accents), spaces, hyphens, apostrophes and periods, starting with a letter. */
export const NAME_PATTERN = /^\p{L}[\p{L}\s.'-]*$/u

export const NAME_MESSAGE = 'Use letters only (spaces, hyphens, apostrophes and periods are allowed)'

/**
 * Names as they are typed: the first letter of each word becomes a capital
 * ("juan carlos" → "Juan Carlos", "dela cruz" → "Dela Cruz"). Other letters
 * are left as typed, so "McDonald" stays as it is.
 */
export function capitalizeName(value: string): string {
  return value.replace(/(^|[\s-])(\p{Ll})/gu, (_match, start: string, letter: string) => start + letter.toLocaleUpperCase())
}

/** Tailwind classes for a required field's label: a red * after the text (not part of its accessible name). */
export const REQUIRED_LABEL = "after:ml-0.5 after:text-red-600 after:content-['*']"

/**
 * Wrap a react-hook-form registration so the field capitalizes names as they
 * are typed, keeping the cursor where it was.
 */
export function withNameCase<T extends UseFormRegisterReturn>(registration: T): T {
  return {
    ...registration,
    onChange: (event: { target: unknown }) => {
      const input = event.target as HTMLInputElement
      const next = capitalizeName(input.value)
      if (next !== input.value) {
        const start = input.selectionStart
        const end = input.selectionEnd
        input.value = next
        if (start !== null) input.setSelectionRange(start, end ?? start)
      }
      return registration.onChange(event)
    },
  }
}

/**
 * A wait the server gave in seconds (retry_after), for people: "45s", "14:05"
 * under an hour, "22 h 47 min" for long waits such as a daily limit. Minutes
 * round up, so the wait shown is never shorter than the real one.
 */
export function formatWait(seconds: number): string {
  const total = Math.max(0, Math.ceil(seconds))
  if (total < 60) return `${total}s`
  if (total < 3600) {
    const minutes = Math.floor(total / 60)
    return `${minutes}:${String(total % 60).padStart(2, '0')}`
  }
  let hours = Math.floor(total / 3600)
  let minutes = Math.ceil((total % 3600) / 60)
  if (minutes === 60) {
    hours += 1
    minutes = 0
  }
  return minutes === 0 ? `${hours} h` : `${hours} h ${minutes} min`
}
