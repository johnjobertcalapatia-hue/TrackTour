import { create } from 'zustand'
import type { RegistrableRole } from '@/features/auth/services/registration-code'

export interface PendingIdFiles {
  front: File | null
  back: File | null
  selfie: File | null
}

/**
 * A sign-up waiting for its email code, carried from the form
 * (/register) to the code page (/register/verify).
 *
 * Kept in memory only: it holds the password and the ID photos, so it is
 * never written to localStorage, sessionStorage or history state. A refresh
 * of the code page loses it on purpose, and the page then sends the person
 * back to the form.
 */
export interface PendingRegistration {
  role: Exclude<RegistrableRole, 'rider'>
  /** The form values to submit, including the password. */
  values: Record<string, unknown>
  files: PendingIdFiles
  email: string
  /** Cooldown from the send response, counted from sentAt. */
  retryAfter: number
  sentAt: number
}

interface PendingRegistrationState {
  pending: PendingRegistration | null
  /** Field errors from /register to show on the form when sent back to it. */
  returnErrors: Record<string, string[]> | null
  start: (pending: PendingRegistration) => void
  /** Back to the form; the form restores the details from here. */
  sendBack: (errors?: Record<string, string[]> | null) => void
  clear: () => void
}

export const usePendingRegistration = create<PendingRegistrationState>((set) => ({
  pending: null,
  returnErrors: null,
  start: (pending) => set({ pending, returnErrors: null }),
  sendBack: (errors = null) => set({ returnErrors: errors }),
  clear: () => set({ pending: null, returnErrors: null }),
}))
