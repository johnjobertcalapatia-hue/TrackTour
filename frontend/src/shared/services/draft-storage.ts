import type { FormDraftData } from '@/shared/types'

const DRAFT_PREFIX = 'form-draft:'
const CURRENT_VERSION = 1

/**
 * Fields that must never be written to a draft (browser storage or the
 * server): passwords and one-time codes. Matched by exact field name.
 */
export const SENSITIVE_DRAFT_FIELDS: readonly string[] = [
  'password',
  'password_confirmation',
  'current_password',
  'new_password',
  'new_password_confirmation',
  'otp',
  'otp_code',
  'mobile_otp_code',
]

/** A copy of the fields without passwords or one-time codes. */
export function stripSensitiveFields<T extends Record<string, unknown>>(fields: T): T {
  if (!fields || typeof fields !== 'object') return fields
  const copy: Record<string, unknown> = { ...fields }
  for (const name of SENSITIVE_DRAFT_FIELDS) delete copy[name]
  return copy as T
}

function hasSensitiveFields(fields: unknown): boolean {
  return !!fields && typeof fields === 'object'
    && SENSITIVE_DRAFT_FIELDS.some((name) => Object.prototype.hasOwnProperty.call(fields, name))
}

function storageKey(draftKey: string): string {
  return `${DRAFT_PREFIX}${draftKey}`
}

/**
 * Sign-up drafts (`register-…`) are kept in localStorage so the details typed
 * survive a refresh, a closed tab or a browser restart (product owner,
 * 2026-11-30); they are removed once the account exists and expire after
 * DRAFT_MAX_AGE_MS. Other form drafts stay in sessionStorage (this tab only).
 * Passwords, one-time codes and files are never in any draft.
 */
const PERSISTENT_DRAFT = /^register-/

function isPersistent(draftKey: string): boolean {
  return PERSISTENT_DRAFT.test(draftKey)
}

function getStorage(draftKey: string): Storage {
  return isPersistent(draftKey) ? localStorage : sessionStorage
}

/** A sign-up draft saved in sessionStorage by an older version moves to localStorage. */
function migrateToPersistent(draftKey: string): void {
  if (!isPersistent(draftKey)) return
  try {
    const old = sessionStorage.getItem(storageKey(draftKey))
    if (old !== null) {
      if (localStorage.getItem(storageKey(draftKey)) === null) localStorage.setItem(storageKey(draftKey), old)
      sessionStorage.removeItem(storageKey(draftKey))
    }
  } catch {}
}

export function getLocalDraft(draftKey: string): FormDraftData | null {
  try {
    migrateToPersistent(draftKey)
    const raw = getStorage(draftKey).getItem(storageKey(draftKey))
    if (!raw) return null
    const parsed: FormDraftData = JSON.parse(raw)
    if (!parsed || typeof parsed.version !== 'number') return null
    if (parsed.version !== CURRENT_VERSION) {
      removeLocalDraft(draftKey)
      return null
    }
    // Drafts saved before passwords were excluded: clean them on read.
    if (hasSensitiveFields(parsed.fields)) {
      parsed.fields = stripSensitiveFields(parsed.fields as Record<string, unknown>)
      getStorage(draftKey).setItem(storageKey(draftKey), JSON.stringify(parsed))
    }
    return parsed
  } catch {
    return null
  }
}

export function saveLocalDraft(draftKey: string, draft: FormDraftData): boolean {
  const data: FormDraftData = { ...draft, fields: stripSensitiveFields((draft.fields ?? {}) as Record<string, unknown>) }
  try {
    const serialized = JSON.stringify(data)
    if (serialized.length > 1_048_576) {
      const stripped = { ...data, fields: {} }
      getStorage(draftKey).setItem(storageKey(draftKey), JSON.stringify(stripped))
      return false
    }
    getStorage(draftKey).setItem(storageKey(draftKey), serialized)
    return true
  } catch (e) {
    if (e instanceof DOMException && e.name === 'QuotaExceededError') {
      removeLocalDraft(draftKey)
    }
    return false
  }
}

export function removeLocalDraft(draftKey: string): void {
  try {
    getStorage(draftKey).removeItem(storageKey(draftKey))
    if (isPersistent(draftKey)) sessionStorage.removeItem(storageKey(draftKey))
  } catch {}
}

export function getAllLocalDraftKeys(): string[] {
  const keys = new Set<string>()
  for (const storage of [sessionStorage, localStorage]) {
    try {
      for (let i = 0; i < storage.length; i++) {
        const key = storage.key(i)
        if (key?.startsWith(DRAFT_PREFIX)) keys.add(key.slice(DRAFT_PREFIX.length))
      }
    } catch {}
  }
  return [...keys]
}

/** Remove passwords and one-time codes from every draft already saved. */
export function scrubSensitiveLocalDrafts(): void {
  for (const key of getAllLocalDraftKeys()) getLocalDraft(key)
}

export const DRAFT_MAX_AGE_MS = 7 * 24 * 60 * 60 * 1000

export function removeExpiredLocalDrafts(): void {
  const keys = getAllLocalDraftKeys()
  const now = Date.now()
  for (const key of keys) {
    const draft = getLocalDraft(key)
    if (draft && draft.lastSaved > 0 && now - draft.lastSaved > DRAFT_MAX_AGE_MS) {
      removeLocalDraft(key)
    }
  }
}
