import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@/shared/services/api', () => ({ ...api, apiErrorMessage: (_e: unknown, f: string) => f }))

const auth = vi.hoisted(() => ({ register: vi.fn() }))
vi.mock('@/features/auth/services/auth-store', () => ({ useAuthStore: () => auth }))

import RiderRegisterPage from '@/features/auth/pages/RiderRegisterPage'
import { latestBirthdate } from '@/features/auth/services/registration-rules'

const municipalities = [
  { id: 1, name: 'Bansud', province: 'Oriental Mindoro', barangays: [{ id: 11, name: 'Poblacion' }] },
  { id: 2, name: 'Gloria', province: 'Oriental Mindoro', barangays: [] },
]

function renderPage() {
  return render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <MemoryRouter initialEntries={['/register/rider']}>
        <Routes>
          <Route path="/register/rider" element={<RiderRegisterPage />} />
          <Route path="/rider/onboarding" element={<p>Onboarding page</p>} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

const change = (label: RegExp | string, value: string) => fireEvent.change(screen.getByLabelText(label), { target: { value } })

async function fillAboutYou() {
  change('First name', 'Juan')
  change('Last name', 'Dela Cruz')
  change('Birthdate', '1990-05-01')
  await waitFor(() => expect(screen.getByRole('option', { name: 'Bansud' })).toBeInTheDocument())
  change('Municipality', '1')
  await waitFor(() => expect(screen.getByRole('option', { name: 'Poblacion' })).toBeInTheDocument())
  change('Barangay', '11')
  change('Street / Sitio / Purok', 'Purok 3')
}

describe('Rider sign-up steps', () => {
  beforeEach(() => {
    // Sign-up drafts persist in localStorage: start every test from a clean form.
    localStorage.clear()
    sessionStorage.clear()
    api.get.mockReset()
    api.post.mockReset()
    auth.register.mockReset()
    api.get.mockImplementation((url: string) => Promise.resolve(url === '/municipalities' ? municipalities : null))
    api.post.mockImplementation((url: string) => Promise.resolve(url === '/auth/check-email' ? { available: true } : { success: true }))
    auth.register.mockResolvedValue({ email: 'juan@example.com', role: 'rider', email_verified_at: '2026-11-24T00:00:00Z' })
  })

  it('keeps what was typed after a refresh, but never the password or the codes', async () => {
    const first = renderPage()
    await fillAboutYou()
    fireEvent.click(screen.getByRole('button', { name: /Next: Contact/ }))
    await screen.findByLabelText('Email')
    change('Email', 'juan@example.com')
    change('Mobile number', '09171234567')
    fireEvent.click(screen.getByRole('button', { name: /Send code/ }))
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/auth/registration-code', { email: 'juan@example.com', role: 'rider', mobile_number: '09171234567' }))
    change('Verification code', '864209')
    await waitFor(() => expect(localStorage.getItem('form-draft:register-rider') ?? '').toContain('juan@example.com'), { timeout: 3000 })
    const saved = localStorage.getItem('form-draft:register-rider') ?? ''
    expect(saved).toContain('Dela Cruz')
    expect(saved).toContain('Purok 3')
    expect(saved).not.toContain('864209')
    expect(saved).not.toContain('otp_code')

    // "Refresh": a new page, same browser storage. Back on Contact with everything filled in.
    first.unmount()
    renderPage()
    expect(await screen.findByLabelText('Email')).toHaveValue('juan@example.com')
    expect(screen.getByLabelText('Mobile number')).toHaveValue('09171234567')
    fireEvent.click(screen.getByRole('button', { name: /Back/ }))
    expect(await screen.findByLabelText('First name')).toHaveValue('Juan')
    expect(screen.getByLabelText('Last name')).toHaveValue('Dela Cruz')
    expect(screen.getByLabelText('Street / Sitio / Purok')).toHaveValue('Purok 3')
    await waitFor(() => expect(screen.getByLabelText('Barangay')).toHaveValue('11'))
  })

  it('stays on About you until the required fields are filled', async () => {
    renderPage()
    fireEvent.click(screen.getByRole('button', { name: /Next: Contact/ }))
    expect(await screen.findByText('First name is required')).toBeInTheDocument()
    expect(screen.getByText('Municipality is required')).toBeInTheDocument()
    expect(screen.getByLabelText('First name')).toBeInTheDocument()
  })

  it('rejects riders under 18', async () => {
    renderPage()
    expect(screen.getByLabelText('Birthdate')).toHaveAttribute('max', latestBirthdate(18))
    change('Birthdate', `${new Date().getFullYear() - 16}-01-01`)
    fireEvent.click(screen.getByRole('button', { name: /Next: Contact/ }))
    expect(await screen.findByText('You must be at least 18 years old to register')).toBeInTheDocument()
  })

  it('needs the emailed code before Contact, then creates the account and opens onboarding', async () => {
    renderPage()
    await fillAboutYou()
    fireEvent.click(screen.getByRole('button', { name: /Next: Contact/ }))
    await screen.findByLabelText('Email')
    change('Email', 'juan@example.com')
    change('Mobile number', '09171234567')
    fireEvent.click(await screen.findByRole('button', { name: /Next: Password/ }))
    expect(await screen.findByText('Verify your email with the code before you continue.')).toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: /Send code/ }))
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/auth/registration-code', { email: 'juan@example.com', role: 'rider', mobile_number: '09171234567' }))
    change('Verification code', '123456')
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }))
    expect(await screen.findByText('Email verified')).toBeInTheDocument()
    expect(screen.getByLabelText('Email')).toBeDisabled()

    // Stage 9: the mobile number is next, by SMS.
    fireEvent.click(screen.getByRole('button', { name: /Next: Password/ }))
    expect(await screen.findByText('Verify your mobile number with the SMS code before you continue.')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: /Send SMS code/ }))
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/auth/registration-mobile-code', { role: 'rider', email: 'juan@example.com', otp_code: '123456', mobile_number: '09171234567' }))
    expect(screen.getByLabelText('Mobile number')).toBeDisabled()
    change('SMS code', '654321')
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }))
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/auth/registration-mobile-code/verify', { mobile_number: '09171234567', mobile_otp_code: '654321' }))
    expect(await screen.findByText('Mobile number verified')).toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: /Next: Password/ }))
    await screen.findByLabelText(/^Password$/)
    change(/^Password$/, 'Secret#123')
    change('Confirm password', 'Secret#123')
    fireEvent.click(screen.getByRole('button', { name: /Next: Review/ }))

    const aboutYou = await screen.findByRole('region', { name: 'About you' })
    expect(within(aboutYou).getByText('Juan Dela Cruz')).toBeInTheDocument()
    expect(within(aboutYou).getByText('Bansud')).toBeInTheDocument()
    expect(within(aboutYou).getByText('Poblacion')).toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: /Create rider account/ }))
    expect(await screen.findByText('You must agree to the Terms and Conditions')).toBeInTheDocument()
    expect(auth.register).not.toHaveBeenCalled()

    fireEvent.click(screen.getByLabelText(/at least 18 years old/))
    fireEvent.click(screen.getByLabelText(/Terms and Conditions/))
    fireEvent.click(screen.getByLabelText(/Privacy Policy/))
    fireEvent.click(screen.getByRole('button', { name: /Create rider account/ }))

    expect(await screen.findByText('Onboarding page')).toBeInTheDocument()
    // The account exists: the sign-up draft is gone from the browser.
    await waitFor(() => expect(localStorage.getItem('form-draft:register-rider')).toBeNull(), { timeout: 3000 })
    const sent = auth.register.mock.calls[0]![0] as FormData
    expect(sent.get('role')).toBe('rider')
    expect(sent.get('municipality_id')).toBe('1')
    expect(sent.get('barangay_id')).toBe('11')
    expect(sent.get('house_no_street')).toBe('Purok 3')
    expect(sent.get('zip_code')).toBeNull()
    expect(sent.get('otp_code')).toBe('123456')
    expect(sent.get('mobile_otp_code')).toBe('654321')
  })

  it('sends the rider back to the step of a field the server rejects', async () => {
    auth.register.mockRejectedValue({ response: { data: { errors: { last_name: ['This name is already registered as a rider.'] } } } })
    renderPage()
    await fillAboutYou()
    fireEvent.click(screen.getByRole('button', { name: /Next: Contact/ }))
    await screen.findByLabelText('Email')
    change('Email', 'juan@example.com')
    change('Mobile number', '09171234567')
    fireEvent.click(screen.getByRole('button', { name: /Send code/ }))
    await screen.findByLabelText('Verification code')
    change('Verification code', '123456')
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }))
    await screen.findByText('Email verified')
    fireEvent.click(screen.getByRole('button', { name: /Send SMS code/ }))
    await screen.findByLabelText('SMS code')
    change('SMS code', '654321')
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }))
    await screen.findByText('Mobile number verified')
    fireEvent.click(screen.getByRole('button', { name: /Next: Password/ }))
    await screen.findByLabelText(/^Password$/)
    change(/^Password$/, 'Secret#123')
    change('Confirm password', 'Secret#123')
    fireEvent.click(screen.getByRole('button', { name: /Next: Review/ }))
    fireEvent.click(await screen.findByLabelText(/at least 18 years old/))
    fireEvent.click(screen.getByLabelText(/Terms and Conditions/))
    fireEvent.click(screen.getByLabelText(/Privacy Policy/))
    fireEvent.click(screen.getByRole('button', { name: /Create rider account/ }))

    await waitFor(() => expect(screen.getByLabelText('Last name')).toBeInTheDocument())
    expect(screen.getAllByText('This name is already registered as a rider.').length).toBeGreaterThan(0)
  })

  it('capitalizes names, marks required fields and shows the age problem while typing', async () => {
    renderPage()
    change('First name', 'pedro')
    change('Last name', 'dela cruz')
    expect(screen.getByLabelText('First name')).toHaveValue('Pedro')
    expect(screen.getByLabelText('Last name')).toHaveValue('Dela Cruz')
    expect(screen.getByLabelText('First name')).toHaveAttribute('aria-required', 'true')
    expect(document.querySelector('label[for="first_name"]')!.className).toContain("after:content-['*']")

    change('Birthdate', `${new Date().getFullYear() - 15}-06-01`)
    expect(await screen.findByText('You must be at least 18 years old to register')).toBeInTheDocument()
  })

  // ── F1: a 429 is shown as the server says, with hours for long waits ──

  async function openContact() {
    renderPage()
    await fillAboutYou()
    fireEvent.click(screen.getByRole('button', { name: /Next: Contact/ }))
    await screen.findByLabelText('Email')
    change('Email', 'juan@example.com')
    change('Mobile number', '09171234567')
  }

  const reject = (status: number, data: Record<string, unknown>) => Promise.reject({ response: { status, data } })

  it('shows a daily sending limit as a limit with its real wait, not as a lockout', async () => {
    api.post.mockImplementation((url: string) => url === '/auth/registration-code'
      ? reject(429, { message: 'Too many verification codes requested today. Please try again in 23 hours.', retry_after: 82000 })
      : Promise.resolve({ available: true }))
    await openContact()
    fireEvent.click(screen.getByRole('button', { name: /Send code/ }))

    expect(await screen.findByText('Too many verification codes requested today. Please try again in 23 hours.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Resend in 22 h 47 min' })).toBeDisabled()
    expect(screen.queryByText(/Too many failed attempts/)).not.toBeInTheDocument()
    expect(screen.queryByText(/1366:40|1365:/)).not.toBeInTheDocument()
  })

  it('a refused resend leaves the code already received usable', async () => {
    let sends = 0
    api.post.mockImplementation((url: string) => {
      if (url === '/auth/registration-code') {
        sends += 1
        return sends === 1
          ? Promise.resolve({ email: 'juan@example.com', retry_after: 1, expires_in_minutes: 10 })
          : reject(429, { message: 'Too many verification codes requested today. Please try again in 2 hours.', retry_after: 7000 })
      }
      return Promise.resolve({ success: true })
    })
    await openContact()
    fireEvent.click(screen.getByRole('button', { name: /Send code/ }))
    await screen.findByLabelText('Verification code')
    fireEvent.click(await screen.findByRole('button', { name: 'Resend' }, { timeout: 3000 }))

    expect(await screen.findByText(/Please try again in 2 hours\./)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Resend in 1 h 57 min' })).toBeDisabled()
    expect(screen.getByLabelText('Verification code')).toBeEnabled()
    change('Verification code', '123456')
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }))
    expect(await screen.findByText('Email verified')).toBeInTheDocument()
  })

  it('a lockout on the code check blocks the code with the server wait in minutes', async () => {
    api.post.mockImplementation((url: string) => url === '/auth/registration-code/verify'
      ? reject(429, { message: 'Too many failed attempts. Please try again in 15 minute(s).', retry_after: 900 })
      : Promise.resolve({ success: true }))
    await openContact()
    fireEvent.click(screen.getByRole('button', { name: /Send code/ }))
    await screen.findByLabelText('Verification code')
    change('Verification code', '000000')
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }))

    expect(await screen.findByText('Too many failed attempts. Try again in 15:00.')).toBeInTheDocument()
    expect(screen.getByLabelText('Verification code')).toBeDisabled()
  })

  it('a 429 without a wait (route throttle) is only a message', async () => {
    api.post.mockImplementation((url: string) => url === '/auth/registration-code/verify'
      ? reject(429, { message: 'Too Many Attempts.' })
      : Promise.resolve({ success: true }))
    await openContact()
    fireEvent.click(screen.getByRole('button', { name: /Send code/ }))
    await screen.findByLabelText('Verification code')
    change('Verification code', '000000')
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }))

    expect(await screen.findByText('Too Many Attempts.')).toBeInTheDocument()
    expect(screen.queryByText(/Too many failed attempts/)).not.toBeInTheDocument()
    expect(screen.getByLabelText('Verification code')).toBeEnabled()
  })

  // ── S9-1: one email code verifies one number ─────────────────────────

  async function verifyEmailThenSendSms() {
    await openContact()
    fireEvent.click(screen.getByRole('button', { name: /Send code/ }))
    await screen.findByLabelText('Verification code')
    change('Verification code', '123456')
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }))
    await screen.findByText('Email verified')
    fireEvent.click(screen.getByRole('button', { name: /Send SMS code/ }))
  }

  it('a different number starts again from a new email code', async () => {
    api.post.mockImplementation((url: string) => Promise.resolve(url === '/auth/registration-mobile-code'
      ? { mobile_number: '0917•••4567', retry_after: 60, expires_in_minutes: 5 }
      : { success: true }))
    await verifyEmailThenSendSms()
    await screen.findByLabelText('SMS code')

    fireEvent.click(screen.getByRole('button', { name: 'Use a different number' }))

    expect(screen.queryByText('Email verified')).not.toBeInTheDocument()
    expect(screen.getByText(/A different mobile number needs a new email code/)).toBeInTheDocument()
    expect(screen.getByLabelText('Mobile number')).toBeEnabled()
    expect(screen.getByLabelText('Email')).toBeEnabled()
    expect(screen.queryByLabelText('SMS code')).not.toBeInTheDocument()
  })

  it('when the server refuses a second number for the same email code, the email is verified again', async () => {
    const message = 'This email code was already used for a different mobile number. To use a new number, request a new email code.'
    api.post.mockImplementation((url: string) => url === '/auth/registration-mobile-code'
      ? reject(422, { message, errors: { otp_code: [message] } })
      : Promise.resolve({ success: true }))
    await verifyEmailThenSendSms()

    expect(await screen.findByText(message)).toBeInTheDocument()
    expect(screen.queryByText('Email verified')).not.toBeInTheDocument()
    expect(screen.getByText('Verify your email to continue.')).toBeInTheDocument()
    expect(screen.queryByLabelText('SMS code')).not.toBeInTheDocument()
  })

  it('an hourly SMS cap holds Resend SMS for the wait the server gave', async () => {
    api.post.mockImplementation((url: string) => url === '/auth/registration-mobile-code'
      ? reject(429, { message: 'Many verification texts are being sent right now. Please try again in 45 minute(s).', retry_after: 2700 })
      : Promise.resolve({ success: true }))
    await verifyEmailThenSendSms()

    expect(await screen.findByText(/Many verification texts are being sent right now/)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Resend in 45:00' })).toBeDisabled()
  })
})
