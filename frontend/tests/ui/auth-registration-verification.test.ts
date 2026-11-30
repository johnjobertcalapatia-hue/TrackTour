import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ post: vi.fn() }))
vi.mock('@/shared/services/api', () => ({ post: api.post }))

import { useAuthStore } from '@/features/auth/services/auth-store'

const tourist = {
  id: 8,
  email: 'tourist@gmail.com',
  role: 'tourist',
  account_status: 'approved',
  email_verified_at: null,
}

describe('registration authentication state', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    localStorage.clear()
    useAuthStore.setState({ user: null, loading: false })
  })

  // The server creates an account only with the emailed code, so every
  // registration comes back verified with a token and signs the user in.
  it('signs in a newly registered (already verified) tourist, replacing any old credential', async () => {
    localStorage.setItem('auth_token', 'stale-token')
    const verifiedTourist = { ...tourist, email_verified_at: '2026-11-29T00:00:00Z' }
    api.post.mockResolvedValue({ user: verifiedTourist, token: 'tourist-token' })

    await useAuthStore.getState().register({ email: tourist.email, otp_code: '123456' })

    expect(api.post).toHaveBeenCalledWith('/register', { email: tourist.email, otp_code: '123456' }, { timeout: 60000 })
    expect(localStorage.getItem('auth_token')).toBe('tourist-token')
    expect(useAuthStore.getState().user).toEqual(verifiedTourist)
  })

  it('signs in a newly registered business owner', async () => {
    const businessOwner = { ...tourist, role: 'business_owner', email: 'owner@example.com' }
    api.post.mockResolvedValue({ user: businessOwner, token: 'owner-token' })

    await useAuthStore.getState().register({ email: businessOwner.email })

    expect(localStorage.getItem('auth_token')).toBe('owner-token')
    expect(useAuthStore.getState().user).toEqual(businessOwner)
  })
})
