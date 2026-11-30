import { describe, expect, it } from 'vitest'
import {
  MINIMUM_AGE, NAME_PATTERN, birthdateProblem, capitalizeName, formatWait, isPhMobile, latestBirthdate, normalizePhMobile,
} from '@/features/auth/services/registration-rules'

/** Stage 3: the sign-up rules shared by the three forms (mirroring RegisterRequest). */
describe('registration rules', () => {
  const today = new Date(2026, 10, 29) // 29 Nov 2026, local time

  it('minimum ages per role', () => {
    expect(MINIMUM_AGE).toEqual({ tourist: 13, business_owner: 18, rider: 18 })
  })

  it('latest allowed birthdate is exactly N years ago', () => {
    expect(latestBirthdate(13, today)).toBe('2013-11-29')
    expect(latestBirthdate(18, today)).toBe('2008-11-29')
    // 29 Feb in a leap year: 18 years earlier has no 29 Feb, so 28 Feb.
    expect(latestBirthdate(18, new Date(2028, 1, 29))).toBe('2010-02-28')
  })

  it('accepts the boundary, rejects a day short and future dates', () => {
    expect(birthdateProblem('2013-11-29', 13, today)).toBeNull()
    expect(birthdateProblem('2013-11-30', 13, today)).toBe('You must be at least 13 years old to register')
    expect(birthdateProblem('2008-11-30', 18, today)).toBe('You must be at least 18 years old to register')
    expect(birthdateProblem('2026-11-30', 13, today)).toBe('Birthdate cannot be in the future')
    expect(birthdateProblem('not a date', 13, today)).toBe('Enter a valid birthdate')
  })

  it('normalizes Philippine mobile numbers to 09XXXXXXXXX', () => {
    expect(normalizePhMobile('+63 917-123-4567')).toBe('09171234567')
    expect(normalizePhMobile('0917 123 4567')).toBe('09171234567')
    expect(normalizePhMobile('9171234567')).toBe('09171234567')
    expect(normalizePhMobile('(0917) 123.4567')).toBe('09171234567')
  })

  it('rejects numbers that are not Philippine mobiles', () => {
    for (const bad of ['12345', '0817 123 4567', '+1 415 555 0100', '091712345678', '639171234567', '']) {
      expect(isPhMobile(bad)).toBe(false)
    }
    expect(isPhMobile('+639171234567')).toBe(true)
  })

  it('capitalizes each word of a name and checks its characters', () => {
    expect(capitalizeName('juan carlos')).toBe('Juan Carlos')
    expect(capitalizeName('dela cruz-santos')).toBe('Dela Cruz-Santos')
    expect(capitalizeName('ñoño')).toBe('Ñoño')
    expect(capitalizeName('McDonald')).toBe('McDonald')
    expect(NAME_PATTERN.test("Ma. O'Neil-Peña")).toBe(true)
    expect(NAME_PATTERN.test('Juan2')).toBe(false)
    expect(NAME_PATTERN.test(' Juan')).toBe(false)
  })

  // F1: the server's retry_after, readable; hours for long waits (daily limits).
  it('formats waits from seconds to minutes and hours', () => {
    expect(formatWait(0)).toBe('0s')
    expect(formatWait(45)).toBe('45s')
    expect(formatWait(60)).toBe('1:00')
    expect(formatWait(905)).toBe('15:05')
    expect(formatWait(900)).toBe('15:00')
    expect(formatWait(3599)).toBe('59:59')
    expect(formatWait(3600)).toBe('1 h')
    expect(formatWait(3601)).toBe('1 h 1 min')
    expect(formatWait(7199)).toBe('2 h')
    expect(formatWait(82000)).toBe('22 h 47 min')
    expect(formatWait(86400)).toBe('24 h')
    expect(formatWait(-5)).toBe('0s')
  })
})
