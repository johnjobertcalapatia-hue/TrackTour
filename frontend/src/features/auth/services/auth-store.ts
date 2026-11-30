import axios from 'axios'
import { create } from 'zustand'
import { API_BASE_URL, get, post } from '@/shared/services/api'
import type { User, AuthResponse } from '@/shared/types'

interface AuthState {
  user: User | null
  loading: boolean
  fetchUser: () => Promise<void>
  login: (email: string, password: string) => Promise<User>
  register: (data: Record<string, unknown>) => Promise<User>
  logout: () => Promise<void>
  setUser: (user: User | null) => void
}

export const useAuthStore = create<AuthState>((set) => ({
  user: null,
  loading: !!localStorage.getItem('auth_token'),

  fetchUser: async () => {
    const token = localStorage.getItem('auth_token')
    if (!token) {
      set({ user: null, loading: false })
      return
    }

    // Only a definitive auth rejection may end the session. Every other
    // failure (axios timeout, network drop, 5xx) is transient and must leave
    // the stored token and current user untouched — otherwise a single slow
    // response logs the rider out of the app.
    const maxAttempts = 3
    for (let attempt = 1; attempt <= maxAttempts; attempt++) {
      try {
        const data = await get<User>('/user')
        set({ user: data, loading: false })
        return
      } catch (error) {
        const status = axios.isAxiosError(error) ? error.response?.status : undefined

        // 401 = token missing/expired/revoked server-side. Genuine logout —
        // unless a NEWER login already replaced the credential on disk while
        // this in-flight /user was travelling (the stale-credential race the
        // api interceptor guards against too). Then this 401 describes the
        // OLD token and must not touch the fresh session. The interceptor may
        // have already cleared the dead token above (on-disk null) — that is
        // still the same (dead) session, so clear the memory too.
        if (status === 401) {
          const onDisk = localStorage.getItem('auth_token')
          if (onDisk === token || onDisk === null) {
            localStorage.removeItem('auth_token')
            set({ user: null, loading: false })
          } else {
            set({ loading: false })
          }
          return
        }

        // No response at all (timeout/network) or a server error: retry a few
        // times, then keep the existing session rather than destroying it.
        const transient = status === undefined || status >= 500
        if (transient && attempt < maxAttempts) {
          await new Promise((resolve) => setTimeout(resolve, 250 * attempt))
          continue
        }

        set({ loading: false })
        return
      }
    }
  },

  login: async (email: string, password: string) => {
    const data = await post<AuthResponse>('/login', { email, password })
    localStorage.setItem('auth_token', data.token)
    set({ user: data.user, loading: false })
    return data.user
  },

  // The account is created only with the emailed code (otp_code in formData),
  // so a successful registration is already verified and signed in.
  register: async (formData: Record<string, unknown>) => {
    const data = await post<AuthResponse>('/register', formData, {
      timeout: 60000,
    })
    localStorage.setItem('auth_token', data.token)
    set({ user: data.user, loading: false })
    return data.user
  },

  logout: async () => {
    const token = localStorage.getItem('auth_token')

    // Clear user and token immediately so React Query, GPS, and all polling
    // stop firing requests against the about-to-be-revoked token.
    localStorage.removeItem('auth_token')
    set({ user: null, loading: false })

    // Revoke the server-side session/token. AuthController::logout is solely
    // responsible for rider status: it sets an idle rider offline and keeps
    // the status untouched when the rider still has an active trip. This may
    // fail if the token is already gone (e.g. 401 interceptor cleared it) —
    // that's fine.
    // Same API base as every other request: a hard-coded '/api/logout' went to
    // the FRONTEND's host in production (API on another domain) → 405, and
    // the token was never revoked (reported 2026-11-09).
    await axios.post(`${API_BASE_URL.replace(/\/+$/, '')}/logout`, null, {
      headers: token ? { Authorization: `Bearer ${token}` } : {},
    }).catch(() => {})
  },

  setUser: (user) => set({ user }),
}))
