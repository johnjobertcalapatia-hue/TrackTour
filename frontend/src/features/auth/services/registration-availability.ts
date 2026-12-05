import { useEffect, useRef } from 'react'
import type { FieldErrors, FieldValues, Resolver, UseFormReturn } from 'react-hook-form'
import { post } from '@/shared/services/api'
import { isPhMobile, normalizePhMobile } from '@/features/auth/services/registration-rules'
import type { RegistrableRole } from '@/features/auth/services/registration-code'

/**
 * Sign-up forms check, as the applicant types, that the email and the mobile
 * number are still free (2026-12-05). A taken one shows its red message under
 * the field right away, so nobody reaches the code step only to be sent back.
 *
 * A "taken" answer is remembered for the exact value it was given for, and the
 * form's resolver keeps showing it (through every Next, trigger and submit)
 * until that field's value changes. The server still has the last word: the
 * email-code step refuses a taken email or number too.
 */
export type AvailabilityField = 'email' | 'mobile_number'

export const EMAIL_TAKEN_MESSAGE = 'This email is already registered.'

const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/
const DEBOUNCE_MS = 500

export interface AvailabilityStore {
  taken: Partial<Record<AvailabilityField, { value: string; message: string }>>
}

export function createAvailabilityStore(): AvailabilityStore {
  return { taken: {} }
}

/** The value as the server compares it, or null when it is not worth asking about yet. */
export function comparableValue(field: AvailabilityField, raw: unknown): string | null {
  const value = String(raw ?? '').trim()
  if (field === 'email') {
    const email = value.toLowerCase()
    return EMAIL_RE.test(email) ? email : null
  }
  return isPhMobile(value) ? normalizePhMobile(value) : null
}

/** Remember a server's "already registered" for this exact value (e.g. from a 422). */
export function markTaken(store: AvailabilityStore, field: AvailabilityField, raw: unknown, message: string) {
  const value = comparableValue(field, raw)
  if (value) store.taken[field] = { value, message }
}

/** Wrap the form's resolver so a known-taken value fails validation like any other rule. */
export function withAvailability<T extends FieldValues>(resolver: Resolver<T>, store: AvailabilityStore): Resolver<T> {
  return async (values, context, options) => {
    const result = await resolver(values, context, options)
    const extra: Record<string, { type: string; message: string }> = {}
    for (const field of Object.keys(store.taken) as AvailabilityField[]) {
      const entry = store.taken[field]
      if (!entry || (result.errors as Record<string, unknown>)[field]) continue
      if (comparableValue(field, (values as Record<string, unknown>)[field]) !== entry.value) continue
      extra[field] = { type: 'taken', message: entry.message }
    }
    if (Object.keys(extra).length === 0) return result
    return { values: {}, errors: { ...result.errors, ...extra } as FieldErrors<T> }
  }
}

async function ask(field: AvailabilityField, value: string, role: RegistrableRole): Promise<string | null> {
  if (field === 'email') {
    const result = await post<{ available: boolean }>('/auth/check-email', { email: value })
    return result.available === false ? EMAIL_TAKEN_MESSAGE : null
  }
  const result = await post<{ available: boolean; message?: string | null }>('/auth/check-mobile', { role, mobile_number: value })
  return result.available === false ? result.message || 'This mobile number is already registered.' : null
}

/**
 * Ask the server about each field a moment after typing stops. Stale answers
 * (for a value no longer in the field) are kept for later but never shown, and
 * a failed probe blocks nothing.
 */
export function useAvailabilityCheck<T extends FieldValues>({
  form,
  role,
  store,
  fields = ['email', 'mobile_number'],
  disabled = false,
}: {
  form: UseFormReturn<T>
  role: RegistrableRole
  store: AvailabilityStore
  fields?: AvailabilityField[]
  disabled?: boolean
}) {
  const watched = form.watch(fields as never) as unknown as unknown[]
  const known = useRef<Partial<Record<AvailabilityField, Set<string>>>>({})
  const key = JSON.stringify(watched)

  useEffect(() => {
    if (disabled) return
    const timers: ReturnType<typeof setTimeout>[] = []
    fields.forEach((field, index) => {
      const value = comparableValue(field, watched[index])
      if (!value || store.taken[field]?.value === value || known.current[field]?.has(value)) return
      timers.push(setTimeout(async () => {
        let message: string | null
        try {
          message = await ask(field, value, role)
        } catch {
          return
        }
        if (message) store.taken[field] = { value, message }
        else (known.current[field] ??= new Set()).add(value)
        const current = comparableValue(field, form.getValues(field as never))
        if (message && current === value) void form.trigger(field as never)
      }, DEBOUNCE_MS))
    })
    return () => timers.forEach(clearTimeout)
    // `key` stands for the watched values.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [key, disabled, role])
}
