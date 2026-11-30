import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react'
import { Link, useLocation, useNavigate } from 'react-router-dom'
import { post } from '@/shared/services/api'
import { useAuthStore } from '@/features/auth/services/auth-store'
import { ApplicationLogo } from '@/shared/components/ApplicationLogo'
import { Alert } from '@/shared/components/Alert'
import { getRoleDashboardPath } from '@/shared/utils'

interface VerificationResponse {
  retry_after?: number
}

export default function VerifyEmailPage() {
  const [code, setCode] = useState('')
  const [error, setError] = useState('')
  const [success, setSuccess] = useState('')
  const [sending, setSending] = useState(false)
  const [sendingLink, setSendingLink] = useState(false)
  const [verifying, setVerifying] = useState(false)
  const { user, logout, fetchUser } = useAuthStore()
  const navigate = useNavigate()
  const location = useLocation()
  const routeState = location.state as {
    email?: string
    returnTo?: string
    verificationMode?: 'link' | 'otp'
  } | null
  const params = new URLSearchParams(location.search)
  const linkMode = params.get('mode') === 'link' || routeState?.verificationMode === 'link'
  const linkVerified = params.get('verified') === '1'
  const [linkEmail, setLinkEmail] = useState(routeState?.email ?? '')
  const didRequestCode = useRef(false)

  const sendCode = useCallback(async () => {
    setError('')
    setSuccess('')
    setSending(true)
    try {
      const response = await post<VerificationResponse>('/email/verification-notification')
      setSuccess(response.retry_after
        ? 'A code was recently sent. Check your inbox or spam folder.'
        : 'A six-digit verification code has been sent to your email.')
    } catch (err: unknown) {
      const axiosErr = err as { response?: { data?: { message?: string } } }
      setError(axiosErr.response?.data?.message || 'Failed to send the verification code. Please try again.')
    } finally {
      setSending(false)
    }
  }, [])

  const resendVerificationLink = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setError('')
    setSuccess('')

    if (!linkEmail.trim().toLowerCase().endsWith('@gmail.com')) {
      setError('Enter the Gmail address used to create your tourist account.')
      return
    }

    setSendingLink(true)
    try {
      await post('/email/verification-link', { email: linkEmail.trim() })
      setSuccess('If an unverified tourist account exists for that Gmail address, a verification link will be sent.')
    } catch (err: unknown) {
      const axiosErr = err as { response?: { data?: { message?: string } } }
      setError(axiosErr.response?.data?.message || 'The verification link could not be sent. Please try again later.')
    } finally {
      setSendingLink(false)
    }
  }

  useEffect(() => {
    if (!linkMode && !didRequestCode.current && user?.email_verified_at == null) {
      didRequestCode.current = true
      void sendCode()
    }
  }, [linkMode, sendCode, user?.email_verified_at])

  const handleVerify = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setError('')
    setSuccess('')
    setVerifying(true)

    try {
      await post('/email/verification-otp', { otp_code: code })
      await fetchUser()

      const state = location.state as { returnTo?: string } | null
      const requestedPath = state?.returnTo
      const fallbackPath = user?.role === 'business_owner'
        ? '/business-owner/account-status'
        : getRoleDashboardPath(user?.role || '')
      const destination = requestedPath?.startsWith('/') && !requestedPath.startsWith('//')
        ? requestedPath
        : fallbackPath

      navigate(destination, { replace: true, state: { emailVerified: true } })
    } catch (err: unknown) {
      const axiosErr = err as { response?: { data?: { message?: string } } }
      setError(axiosErr.response?.data?.message || 'The verification code could not be validated.')
    } finally {
      setVerifying(false)
    }
  }

  const handleLogout = async () => {
    await logout()
  }

  return (
    <div className="min-h-screen glass-bg glass-bg-orbs flex flex-col items-center justify-center px-6 py-12">
      <div className="mb-6">
        <Link to="/">
          <ApplicationLogo className="w-30 h-30" />
        </Link>
      </div>

      <div className="w-full max-w-md px-6 py-5 glass-card rounded-2xl">
        {linkMode ? (
          linkVerified ? (
            <div className="space-y-4 text-center">
              <h1 className="text-2xl font-bold text-ink">Email verified</h1>
              <p className="text-sm text-ink-soft" role="status">
                Your tourist account is verified. You can now sign in to TrackTour.
              </p>
              <Link to="/login" className="btn-primary block w-full py-3 px-4 font-medium">
                Sign In
              </Link>
            </div>
          ) : (
            <>
              <h1 className="text-2xl font-bold text-center text-ink mb-2">Verify your Gmail address</h1>
              <p className="text-center text-sm text-ink-soft mb-6">
                Your tourist account stays unverified until you use the link sent to your Gmail inbox.
              </p>

              {params.get('verified') === '0' && (
                <Alert
                  type="error"
                  message="That verification link is invalid or expired. Request a new link below."
                  onDismiss={() => setError('')}
                />
              )}
              {params.get('delivery') === 'failed' && (
                <Alert
                  type="error"
                  message="Your account was saved, but we could not send the verification link. Request another below."
                  onDismiss={() => setError('')}
                />
              )}
              {error && <Alert type="error" message={error} onDismiss={() => setError('')} />}
              {success && <Alert type="success" message={success} onDismiss={() => setSuccess('')} />}

              {params.get('sent') === '1' && (
                <p className="mb-4 text-center text-sm text-ink-soft" role="status">
                  A verification link was sent. Check your Gmail inbox and spam folder.
                </p>
              )}

              <form className="space-y-4" onSubmit={resendVerificationLink}>
                <label htmlFor="verification-link-email" className="block text-sm font-medium text-ink">
                  Gmail address
                </label>
                <input
                  id="verification-link-email"
                  type="email"
                  autoComplete="email"
                  required
                  value={linkEmail}
                  onChange={(event) => setLinkEmail(event.target.value)}
                  className="w-full rounded-xl border border-white/50 bg-white/70 px-4 py-3 text-ink"
                />
                <button
                  type="submit"
                  disabled={sendingLink}
                  className="btn-primary w-full py-3 px-4 font-medium disabled:opacity-50"
                >
                  {sendingLink ? 'Sending...' : 'Resend verification link'}
                </button>
              </form>
              <Link to="/login" className="mt-4 block text-center text-sm font-medium text-primary hover:text-primary-dark">
                Back to Sign In
              </Link>
            </>
          )
        ) : (
          <>
        <h1 className="text-2xl font-bold text-center text-ink mb-2">Verify Your Email</h1>
        <p className="text-center text-sm text-ink-soft mb-6">
          Enter the six-digit code sent to <strong>{user?.email || 'your email address'}</strong>.
          The code expires after 10 minutes.
        </p>

        {error && <Alert type="error" message={error} onDismiss={() => setError('')} />}
        {success && <Alert type="success" message={success} onDismiss={() => setSuccess('')} />}

        <form className="space-y-4" onSubmit={handleVerify}>
          <label htmlFor="email-verification-code" className="block text-sm font-medium text-ink">
            Verification code
          </label>
          <input
            id="email-verification-code"
            autoComplete="one-time-code"
            inputMode="numeric"
            pattern="[0-9]{6}"
            maxLength={6}
            required
            value={code}
            onChange={(event) => setCode(event.target.value.replace(/\D/g, '').slice(0, 6))}
            className="w-full rounded-xl border border-white/50 bg-white/70 px-4 py-3 text-center text-xl tracking-[0.5em] text-ink"
            aria-label="Six-digit email verification code"
          />
          <button
            type="submit"
            disabled={verifying || code.length !== 6}
            className="btn-primary w-full py-3 px-4 font-medium disabled:opacity-50"
          >
            {verifying ? 'Verifying...' : 'Verify Email'}
          </button>
        </form>

        <div className="mt-4 space-y-3">
          <button
            type="button"
            onClick={() => void sendCode()}
            disabled={sending}
            className="w-full py-3 px-4 font-medium text-primary hover:text-primary-dark disabled:opacity-50"
          >
            {sending ? 'Sending...' : 'Resend Code'}
          </button>
          <button
            type="button"
            onClick={handleLogout}
            className="w-full py-3 px-4 bg-white/60 hover:bg-white/90 text-ink font-medium rounded-xl border border-white/40 transition-all"
          >
            Sign Out
          </button>
        </div>

        <p className="mt-6 text-center text-sm text-ink-soft">
          <Link to="/login" className="font-medium text-primary hover:text-primary-dark">
            Back to Sign In
          </Link>
        </p>
          </>
        )}
      </div>

      <p className="mt-6 text-xs text-ink-soft/70">
        &copy; {new Date().getFullYear()} Bansud Tourism. All rights reserved.
      </p>
    </div>
  )
}
