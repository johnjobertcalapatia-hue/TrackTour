import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), del: vi.fn() }))
vi.mock('@/shared/services/api', () => api)

import {
  DRAFT_MAX_AGE_MS, getLocalDraft, removeExpiredLocalDrafts, removeLocalDraft, saveLocalDraft, scrubSensitiveLocalDrafts, stripSensitiveFields,
} from '@/shared/services/draft-storage'
import { fetchServerDraft, saveServerDraft } from '@/shared/services/draft-api'

/** Stage 3 (audit S2): drafts never keep passwords or one-time codes. */
describe('draft sensitive fields', () => {
  beforeEach(() => {
    sessionStorage.clear()
    localStorage.clear()
    vi.clearAllMocks()
  })

  const fields = {
    first_name: 'Juan',
    password: 'Secret#123',
    password_confirmation: 'Secret#123',
    otp_code: '123456',
  }

  it('strips passwords and codes', () => {
    expect(stripSensitiveFields(fields)).toEqual({ first_name: 'Juan' })
  })

  it('never writes them to browser storage', () => {
    saveLocalDraft('register-tourist', { version: 1, lastSaved: Date.now(), formId: 'register', fields })

    // Sign-up drafts are kept in localStorage (they survive a refresh).
    const raw = localStorage.getItem('form-draft:register-tourist') ?? ''
    expect(raw).toContain('Juan')
    expect(raw).not.toContain('Secret#123')
    expect(raw).not.toContain('123456')
  })

  it('cleans drafts saved by older versions, on read and at startup', () => {
    const old = (key: string) => sessionStorage.setItem(`form-draft:${key}`, JSON.stringify({ version: 1, lastSaved: Date.now(), formId: 'register', fields }))
    old('register-tourist')
    old('register-business_owner')

    // Old sign-up drafts in sessionStorage are cleaned and moved to localStorage.
    expect(getLocalDraft('register-tourist')?.fields).toEqual({ first_name: 'Juan' })
    expect(localStorage.getItem('form-draft:register-tourist')).not.toContain('Secret#123')
    expect(sessionStorage.getItem('form-draft:register-tourist')).toBeNull()

    scrubSensitiveLocalDrafts()
    expect(localStorage.getItem('form-draft:register-business_owner')).not.toContain('Secret#123')
    expect(localStorage.getItem('form-draft:register-business_owner')).toContain('Juan')
  })

  it('never sends them to the server and drops them from server drafts', async () => {
    api.post.mockResolvedValue({})
    await saveServerDraft('register-tourist', 'register', { version: 1, lastSaved: 0, formId: 'register', fields })
    expect(api.post.mock.calls[0]![1].fields).toEqual({ first_name: 'Juan' })

    api.get.mockResolvedValue({ version: 1, updated_at: '2026-11-29T00:00:00Z', form_id: 'register', fields })
    expect((await fetchServerDraft('register-tourist'))?.fields).toEqual({ first_name: 'Juan' })
  })

  it('keeps sign-up drafts in localStorage, other forms in sessionStorage, and never the SMS code', () => {
    const draft = (f: Record<string, unknown>) => ({ version: 1, lastSaved: Date.now(), formId: 'x', fields: f })
    saveLocalDraft('register-rider', draft({ first_name: 'Ana', mobile_otp_code: '654321' }))
    saveLocalDraft('bo-menu-create', draft({ name: 'Adobo' }))

    expect(localStorage.getItem('form-draft:register-rider')).toContain('Ana')
    expect(localStorage.getItem('form-draft:register-rider')).not.toContain('654321')
    expect(sessionStorage.getItem('form-draft:register-rider')).toBeNull()
    expect(sessionStorage.getItem('form-draft:bo-menu-create')).toContain('Adobo')
    expect(localStorage.getItem('form-draft:bo-menu-create')).toBeNull()

    removeLocalDraft('register-rider')
    expect(localStorage.getItem('form-draft:register-rider')).toBeNull()
  })

  it('drops sign-up drafts older than a week', () => {
    saveLocalDraft('register-tourist', { version: 1, lastSaved: Date.now() - DRAFT_MAX_AGE_MS - 1000, formId: 'register', fields: { first_name: 'Old' } })
    saveLocalDraft('register-rider', { version: 1, lastSaved: Date.now() - 60_000, formId: 'register', fields: { first_name: 'New' } })
    removeExpiredLocalDrafts()
    expect(localStorage.getItem('form-draft:register-tourist')).toBeNull()
    expect(localStorage.getItem('form-draft:register-rider')).toContain('New')
  })
})
