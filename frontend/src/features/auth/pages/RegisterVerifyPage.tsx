import { useEffect, useRef, useState, type FormEvent } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { ArrowLeft, ArrowRight, Check, Loader2, MailCheck, Smartphone } from 'lucide-react'
import AuthBrandPanel, { AUTH_FONT } from '@/features/auth/components/AuthBrandPanel'
import { useAuthStore } from '@/features/auth/services/auth-store'
import {
  readApiError, sendMobileCode, sendRegistrationCode, verifyRegistrationCode,
} from '@/features/auth/services/registration-code'
import { usePendingRegistration } from '@/features/auth/services/pending-registration'
import { formatWait } from '@/features/auth/services/registration-rules'
import { removeLocalDraft } from '@/shared/services/draft-storage'
import { resolvePostAuthDestination } from '@/shared/services/pending-action'

const BRAND = {
  tourist: {
    eyebrow: 'Explore. Discover. Enjoy.',
    headline: 'Start exploring',
    description: 'Create a free tourist account to order food, book stays and ride around Bansud, all in one place.',
    tag: 'Join TrackTour',
  },
  business_owner: {
    eyebrow: 'For business owners',
    headline: 'Grow your business in',
    description: 'Register as a business owner, get approved by the Tourism Office, then list your restaurant, resort or attraction on TrackTour.',
    tag: 'Business owner',
  },
} as const

type Phase = 'email' | 'mobile'

function maskMobile(mobile: string): string {
  return mobile.length >= 8 ? `${mobile.slice(0, 4)}•••${mobile.slice(-4)}` : mobile
}

const codeInputClass = (error: string) =>
  `w-full rounded-2xl border bg-white py-3 text-center text-2xl font-semibold tracking-[0.5em] text-[#14351F] shadow-sm outline-none transition focus:border-[#2E8B57] focus:ring-4 focus:ring-[#2E8B57]/15 ${error ? 'border-red-300' : 'border-[#E2E8E3]'}`
const primaryButton = 'flex w-full items-center justify-center gap-2 rounded-full bg-[#0B5D2E] px-4 py-3.5 text-sm font-bold text-white shadow-[0_10px_24px_rgba(11,93,46,0.30)] transition hover:bg-[#094A25] disabled:opacity-50'

/**
 * Step two of the tourist and business owner sign-ups: the email code, then
 * the SMS code (Stage 9). The account is created only after both are right.
 * The details come from the form in memory (usePendingRegistration); after a
 * refresh they are gone on purpose and the page sends the person back.
 */
export default function RegisterVerifyPage() {
  const [searchParams] = useSearchParams()
  const role = searchParams.get('role') === 'business_owner' ? 'business_owner' : 'tourist'
  const formPath = `/register?role=${role}`
  const brand = BRAND[role]
  const pending = usePendingRegistration((s) => (s.pending?.role === role ? s.pending : null))
  const { start, sendBack, clear } = usePendingRegistration()
  const { register: registerUser } = useAuthStore()
  const navigate = useNavigate()

  const [phase, setPhase] = useState<Phase>('email')
  const [code, setCode] = useState('')
  /** The email code, kept in memory once checked; sent again with the SMS code. */
  const [emailCode, setEmailCode] = useState('')
  const [smsSent, setSmsSent] = useState(false)
  const [maskedMobile, setMaskedMobile] = useState(() => maskMobile(String(pending?.values.mobile_number ?? '')))
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  const [busy, setBusy] = useState(false)
  const [emailCooldown, setEmailCooldown] = useState(() =>
    pending ? Math.max(0, pending.retryAfter - Math.floor((Date.now() - pending.sentAt) / 1000)) : 0)
  const [smsCooldown, setSmsCooldown] = useState(0)
  const inputRef = useRef<HTMLInputElement>(null)

  useEffect(() => { inputRef.current?.focus() }, [phase])

  useEffect(() => {
    if (emailCooldown <= 0 && smsCooldown <= 0) return
    const timer = setTimeout(() => {
      setEmailCooldown((s) => Math.max(0, s - 1))
      setSmsCooldown((s) => Math.max(0, s - 1))
    }, 1000)
    return () => clearTimeout(timer)
  }, [emailCooldown, smsCooldown])

  const backToForm = (errors?: Record<string, string[]>) => {
    sendBack(errors ?? null)
    navigate(formPath)
  }

  const resetMessages = () => { setError(''); setNotice('') }

  /** The email code ran out (or was replaced): back to step 1 for a new one. */
  const emailCodeExpired = (message?: string) => {
    setPhase('email')
    setEmailCode('')
    setSmsSent(false)
    setCode('')
    setError(message ?? 'Your email code has expired. Request a new email code to continue.')
  }

  /** Text the SMS code; true when it was sent. */
  const sendSms = async (verifiedEmailCode: string): Promise<boolean> => {
    if (!pending) return false
    try {
      const sent = await sendMobileCode({
        role,
        email: pending.email,
        emailCode: verifiedEmailCode,
        mobileNumber: String(pending.values.mobile_number ?? ''),
      })
      setSmsSent(true)
      setMaskedMobile(sent.mobile_number)
      setSmsCooldown(sent.retry_after)
      setNotice('')
      return true
    } catch (err: unknown) {
      const apiError = readApiError(err)
      if (apiError.errors?.mobile_number) {
        // The number itself is the problem (format or already registered).
        backToForm({ mobile_number: apiError.errors.mobile_number })
        return false
      }
      if (apiError.errors?.otp_code) {
        emailCodeExpired(apiError.errors.otp_code[0])
        return false
      }
      // A failed send leaves no live SMS code on the server (the old one was replaced).
      if (apiError.status === 503) setSmsSent(false)
      // A limit (per number, per email, hourly cap): hold Resend for the wait given.
      if (apiError.status === 429 && apiError.retryAfter) setSmsCooldown(apiError.retryAfter)
      setError(apiError.message || 'We could not send the SMS code. Please try again.')
      return false
    }
  }

  // Step 1: check the email code (not used up), then text the SMS code.
  const submitEmailCode = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (!pending) return
    if (code.length !== 6) { setError('Enter the 6-digit code from the email.'); return }
    resetMessages()
    setBusy(true)
    try {
      await verifyRegistrationCode(pending.email, code)
      setEmailCode(code)
      setCode('')
      setPhase('mobile')
      await sendSms(code)
    } catch (err: unknown) {
      const apiError = readApiError(err)
      setError(apiError.errors?.otp_code?.[0] ?? apiError.message ?? 'The code could not be checked. Please try again.')
      setCode('')
      inputRef.current?.focus()
    } finally {
      setBusy(false)
    }
  }

  // Step 2: create the account with both codes.
  const submitSmsCode = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (!pending) return
    if (code.length !== 6) { setError('Enter the 6-digit code from the SMS.'); return }
    resetMessages()
    setBusy(true)

    const fd = new FormData()
    Object.entries(pending.values).forEach(([key, val]) => {
      if (val !== undefined && val !== null && val !== '') fd.append(key, String(val))
    })
    fd.append('otp_code', emailCode)
    fd.append('mobile_otp_code', code)
    if (pending.files.front) fd.append('valid_id_front', pending.files.front)
    if (pending.files.back) fd.append('valid_id_back', pending.files.back)
    if (pending.files.selfie) fd.append('selfie_holding_id', pending.files.selfie)

    try {
      const user = await registerUser(fd as unknown as Record<string, unknown>)
      removeLocalDraft(`register-${role}`)
      clear()
      const destination = user.role === 'business_owner'
        ? '/business-owner/account-status'
        : resolvePostAuthDestination(user.role)
      navigate(destination, { replace: true, state: { emailVerified: true } })
    } catch (err: unknown) {
      const apiError = readApiError(err)
      if (apiError.errors?.otp_code) {
        emailCodeExpired()
      } else if (apiError.errors?.mobile_otp_code || apiError.status === 429) {
        setError(apiError.errors?.mobile_otp_code?.[0] ?? apiError.message ?? 'Too many failed attempts. Please try again later.')
        setCode('')
        inputRef.current?.focus()
      } else {
        backToForm(apiError.errors ?? { form: [apiError.message || 'Registration failed. Please try again.'] })
      }
    } finally {
      setBusy(false)
    }
  }

  const resendEmail = async () => {
    if (!pending) return
    resetMessages()
    setBusy(true)
    try {
      const sent = await sendRegistrationCode(pending.email, role)
      start({ ...pending, retryAfter: sent.retry_after, sentAt: Date.now() })
      setEmailCooldown(sent.retry_after)
      setCode('')
      setNotice('A new email code is on its way. Check your inbox and spam folder.')
      inputRef.current?.focus()
    } catch (err: unknown) {
      const apiError = readApiError(err)
      // A daily limit or lockout: hold Resend for the wait the server gave.
      if (apiError.status === 429 && apiError.retryAfter) setEmailCooldown(apiError.retryAfter)
      setError(apiError.errors ? Object.values(apiError.errors)[0]?.[0] ?? 'Could not send a new code.' : apiError.message || 'Could not send a new code.')
    } finally {
      setBusy(false)
    }
  }

  const resendSms = async () => {
    resetMessages()
    setBusy(true)
    try {
      if (await sendSms(emailCode)) {
        setCode('')
        setNotice('A new SMS code is on its way.')
      }
    } finally {
      setBusy(false)
    }
  }

  const isEmail = phase === 'email'

  return (
    <div className="min-h-screen bg-[#FAFAF5] lg:grid lg:grid-cols-[1.05fr_1fr]" style={AUTH_FONT}>
      <AuthBrandPanel eyebrow={brand.eyebrow} headline={brand.headline} highlight="Oriental Mindoro" description={brand.description} />

      <main className="flex items-center justify-center px-5 py-10 sm:px-10 lg:min-h-screen">
        <div className="w-full max-w-lg">
          <p className="flex items-center gap-3 text-sm font-bold uppercase tracking-wide text-[#E0A800]">
            <span className="h-1.5 w-7 rounded-full bg-[#FFD000]" aria-hidden="true" /> {brand.tag}
          </p>
          <h1 className="mt-2 text-3xl font-bold text-[#0B5D2E] sm:text-4xl">{isEmail ? 'Check your email' : 'Check your phone'}</h1>

          {pending && (
            <ol className="mt-6 flex gap-2 text-xs font-semibold" aria-label="Verification steps">
              <li className={`flex flex-1 items-center gap-1.5 rounded-full px-3 py-2 ${isEmail ? 'bg-[#0B5D2E] text-white' : 'bg-[#EAF6ED] text-[#0B5D2E]'}`} aria-current={isEmail ? 'step' : undefined}>
                {!isEmail && <Check className="h-3.5 w-3.5" aria-hidden="true" />} 1. Email{!isEmail && <span className="sr-only"> (verified)</span>}
              </li>
              <li className={`flex flex-1 items-center gap-1.5 rounded-full px-3 py-2 ${isEmail ? 'bg-[#F1F3F1] text-[#7A867F]' : 'bg-[#0B5D2E] text-white'}`} aria-current={!isEmail ? 'step' : undefined}>
                2. Mobile number
              </li>
            </ol>
          )}

          <div className="mt-6 rounded-3xl bg-white p-6 shadow-[0_18px_44px_rgba(6,40,20,0.10)] ring-1 ring-[#E7E2D6] sm:p-8">
            {!pending ? (
              <div role="status">
                <p className="text-base font-semibold text-[#14351F]">Please fill in the sign-up form again</p>
                <p className="mt-2 text-sm text-[#5B6A60]">
                  For your security, your password and ID photos are not kept when this page is refreshed or opened directly.
                  Go back to the form and submit it again. If you already received a code, it still works until it expires.
                </p>
                <Link to={formPath} className={`mt-6 ${primaryButton}`}>
                  <ArrowLeft className="h-4 w-4" /> Back to sign-up
                </Link>
              </div>
            ) : (
              <>
                <span className="flex h-12 w-12 items-center justify-center rounded-2xl bg-[#EAF6ED] text-[#0B5D2E]" aria-hidden="true">
                  {isEmail ? <MailCheck className="h-6 w-6" /> : <Smartphone className="h-6 w-6" />}
                </span>
                <p className="mt-4 text-sm text-[#5B6A60]">
                  {isEmail ? (
                    <>We sent a 6-digit code to <strong className="break-all text-[#14351F]">{pending.email}</strong>. Enter it to continue.</>
                  ) : smsSent ? (
                    <>Your email is verified. We sent a 6-digit code by SMS to <strong className="text-[#14351F]">{maskedMobile}</strong>.</>
                  ) : (
                    <>Your email is verified. Now we need to text a code to <strong className="text-[#14351F]">{maskedMobile}</strong>.</>
                  )}{' '}
                  Your account is only created after both your email and mobile number are verified.
                </p>

                <form onSubmit={isEmail ? submitEmailCode : submitSmsCode} noValidate className="mt-6 space-y-4">
                  <div>
                    <label htmlFor="registration-code" className="mb-1.5 block text-sm font-semibold text-[#14351F]">
                      {isEmail ? 'Verification code' : 'SMS code'}
                    </label>
                    <input
                      key={phase}
                      ref={inputRef}
                      id="registration-code"
                      inputMode="numeric"
                      autoComplete="one-time-code"
                      maxLength={6}
                      value={code}
                      disabled={!isEmail && !smsSent}
                      onChange={(event) => setCode(event.target.value.replace(/\D/g, '').slice(0, 6))}
                      aria-invalid={Boolean(error)}
                      aria-describedby={error ? 'registration-code-error' : 'registration-code-hint'}
                      className={`${codeInputClass(error)} disabled:bg-[#F4F6F4]`}
                      placeholder="••••••"
                    />
                    {error ? (
                      <p id="registration-code-error" role="alert" className="mt-1.5 text-xs text-red-600">{error}</p>
                    ) : (
                      <p id="registration-code-hint" className="mt-1.5 text-xs text-[#7A867F]">
                        {isEmail ? "The email code expires in 10 minutes. Check your spam folder if you don't see it." : 'The SMS code expires in 5 minutes.'}
                      </p>
                    )}
                    {notice && <p role="status" className="mt-1.5 text-xs text-[#0B5D2E]">{notice}</p>}
                  </div>

                  <button type="submit" disabled={busy || code.length !== 6 || (!isEmail && !smsSent)} className={primaryButton}>
                    {busy
                      ? <><Loader2 className="h-4 w-4 animate-spin" /> {isEmail ? 'Checking...' : 'Creating your account...'}</>
                      : isEmail ? <>Verify email <ArrowRight className="h-4 w-4" /></> : <>Verify and create account <ArrowRight className="h-4 w-4" /></>}
                  </button>
                </form>

                <div className="mt-4 flex items-center justify-between gap-3 text-sm">
                  <button type="button" onClick={() => backToForm()} disabled={busy} className="inline-flex items-center gap-1 font-semibold text-[#5B6A60] hover:text-[#0B5D2E] disabled:opacity-40">
                    <ArrowLeft className="h-3.5 w-3.5" /> Change email or details
                  </button>
                  {isEmail ? (
                    <button type="button" onClick={() => void resendEmail()} disabled={busy || emailCooldown > 0} className="font-semibold text-[#0B5D2E] hover:text-[#E0A800] disabled:text-[#9AA5A0]">
                      {emailCooldown > 0 ? `Resend code in ${formatWait(emailCooldown)}` : 'Resend code'}
                    </button>
                  ) : (
                    <button type="button" onClick={() => void resendSms()} disabled={busy || smsCooldown > 0} className="font-semibold text-[#0B5D2E] hover:text-[#E0A800] disabled:text-[#9AA5A0]">
                      {smsCooldown > 0 ? `Resend SMS in ${formatWait(smsCooldown)}` : smsSent ? 'Resend SMS' : 'Send SMS code'}
                    </button>
                  )}
                </div>
              </>
            )}
          </div>

          <div className="mt-6 flex items-center justify-end text-xs text-[#7A867F]">
            <span>&copy; {new Date().getFullYear()} TrackTour — Bansud Tourism Office</span>
          </div>
        </div>
      </main>
    </div>
  )
}
