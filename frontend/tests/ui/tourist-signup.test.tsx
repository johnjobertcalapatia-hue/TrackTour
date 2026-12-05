import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

/**
 * Tourist sign-up (/register, 2026-11-24 redesign): same layout as the
 * sign-in page, grouped fields with an error under each, a live password
 * checklist. Submitting emails a code and opens the code page
 * (/register/verify); the account is created only once that code is entered,
 * so a new tourist is verified and signed in.
 */
const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@/shared/services/api', () => ({ ...api, API_BASE_URL: 'http://localhost/api', default: api }))

import RegisterPage from '@/features/auth/pages/RegisterPage'
import { useAuthStore } from '@/features/auth/services/auth-store'
import RegisterVerifyPage from '@/features/auth/pages/RegisterVerifyPage'
import { usePendingRegistration } from '@/features/auth/services/pending-registration'
import { latestBirthdate } from '@/features/auth/services/registration-rules'

function Where() {
  const loc = useLocation()
  return <output data-testid="where">{loc.pathname}{loc.search}</output>
}

function renderSignUp(path = '/register') {
  return render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <MemoryRouter initialEntries={[path]}>
        <Routes>
          <Route path="/register" element={<RegisterPage />} />
          <Route path="/register/verify" element={<RegisterVerifyPage />} />
          <Route path="/tourist/dashboard" element={<p>Tourist home</p>} />
        </Routes>
        <Where />
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

const registerUser = vi.fn()

/** Step two of sign-up: the email code, then the SMS code (Stage 9). */
async function enterBothCodes(emailCode = '123456', smsCode = '654321') {
  await screen.findByRole('heading', { level: 1, name: 'Check your email' })
  fireEvent.change(screen.getByLabelText('Verification code'), { target: { value: emailCode } })
  fireEvent.click(screen.getByRole('button', { name: /Verify email/ }))
  await screen.findByRole('heading', { level: 1, name: 'Check your phone' })
  await screen.findByText('0917•••4567')
  fireEvent.change(screen.getByLabelText('SMS code'), { target: { value: smsCode } })
  fireEvent.click(screen.getByRole('button', { name: /Verify and create account/ }))
}

function fillValidTourist() {
  const fill = (label: string, value: string) => fireEvent.change(screen.getByLabelText(label), { target: { value } })
  fill('First name', 'Juan'); fill('Last name', 'Dela Cruz'); fill('Birthdate', '2000-05-01')
  fill('Email', 'juan@gmail.com'); fill('Mobile number', '09171234567')
  fill('Password', 'Abcdefg1!'); fill('Confirm password', 'Abcdefg1!')
}

beforeEach(() => {
  vi.clearAllMocks()
  localStorage.clear()
  sessionStorage.clear()
  api.get.mockResolvedValue({})
  api.post.mockImplementation(async (url: string) => (url === '/auth/registration-mobile-code'
    ? { mobile_number: '0917•••4567', retry_after: 60, expires_in_minutes: 5 }
    : { email: 'x', retry_after: 60, expires_in_minutes: 10 }))
  useAuthStore.setState({ register: registerUser } as never)
  usePendingRegistration.getState().clear()
})

describe('Tourist sign-up', () => {
  it('uses the sign-in layout: brand panel, heading and a link back to sign in', () => {
    renderSignUp()
    expect(screen.getByRole('heading', { level: 1, name: 'Create your account' })).toBeInTheDocument()
    expect(screen.getByTestId('login-background-video')).toBeInTheDocument()
    expect(screen.getByText('Start exploring')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Sign in' })).toHaveAttribute('href', '/login')
    // Labelled fields in three groups.
    for (const name of ['First name', 'Middle name (optional)', 'Last name', 'Birthdate', 'Email', 'Mobile number', 'Password', 'Confirm password']) {
      expect(screen.getByLabelText(name)).toBeInTheDocument()
    }
    expect(screen.getAllByRole('group').map((g) => g.querySelector('legend')?.textContent)).toEqual(['About you', 'How to reach you', 'Password'])
  })

  it('shows each problem under its field, not in a banner', async () => {
    renderSignUp()
    fireEvent.click(screen.getByRole('button', { name: /Create account/ }))
    expect(await screen.findByText('First name is required')).toBeInTheDocument()
    expect(screen.getByText('Last name is required')).toBeInTheDocument()
    expect(screen.getByText('Please enter a valid email')).toBeInTheDocument()
    expect(screen.getByLabelText('First name')).toHaveAttribute('aria-invalid', 'true')
    expect(screen.getByLabelText('First name')).toHaveAttribute('aria-describedby', 'first_name-error')
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
    expect(registerUser).not.toHaveBeenCalled()
  })

  it('ticks the password rules as they are met', () => {
    renderSignUp()
    const rules = within(screen.getByRole('list', { name: 'Password requirements' }))
    fireEvent.change(screen.getByLabelText('Password'), { target: { value: 'abc' } })
    expect(rules.getByText('A lowercase letter')).toHaveTextContent('(done)')
    expect(rules.getByText('At least 8 characters')).toHaveTextContent('(not yet)')
    fireEvent.change(screen.getByLabelText('Password'), { target: { value: 'Abcdefg1!' } })
    for (const rule of ['At least 8 characters', 'An uppercase letter', 'A lowercase letter', 'A number', 'A symbol']) {
      expect(rules.getByText(rule)).toHaveTextContent('(done)')
    }
    // One toggle shows both password fields.
    fireEvent.click(screen.getByRole('button', { name: 'Show password' }))
    expect(screen.getByLabelText('Password')).toHaveAttribute('type', 'text')
    expect(screen.getByLabelText('Confirm password')).toHaveAttribute('type', 'text')
  })

  it('emails a code first and creates the account only with that code', async () => {
    registerUser.mockResolvedValue({ role: 'tourist', email: 'juan@gmail.com', email_verified_at: '2026-11-29T00:00:00Z' })
    renderSignUp()
    fillValidTourist()
    fireEvent.click(screen.getByRole('button', { name: /Create account/ }))

    expect(await screen.findByRole('heading', { level: 1, name: 'Check your email' })).toBeInTheDocument()
    expect(screen.getByTestId('where')).toHaveTextContent('/register/verify?role=tourist')
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(api.post).toHaveBeenCalledWith('/auth/registration-code', { email: 'juan@gmail.com', role: 'tourist', mobile_number: '09171234567' })
    expect(screen.getByText('juan@gmail.com')).toBeInTheDocument()
    expect(registerUser).not.toHaveBeenCalled()

    await enterBothCodes('123456', '654321')

    // The SMS went out only after the email code checked out, with that code.
    expect(api.post).toHaveBeenCalledWith('/auth/registration-code/verify', { email: 'juan@gmail.com', otp_code: '123456' })
    expect(api.post).toHaveBeenCalledWith('/auth/registration-mobile-code', { role: 'tourist', email: 'juan@gmail.com', otp_code: '123456', mobile_number: '09171234567' })
    await waitFor(() => expect(registerUser).toHaveBeenCalledTimes(1))
    const sent = registerUser.mock.calls[0]![0] as FormData
    expect(sent.get('role')).toBe('tourist')
    expect(sent.get('otp_code')).toBe('123456')
    expect(sent.get('mobile_otp_code')).toBe('654321')
    expect(sent.get('first_name')).toBe('Juan')
    expect(sent.get('mobile_number')).toBe('09171234567')
    expect(await screen.findByText('Tourist home')).toBeInTheDocument()
  })

  it('stays on the email step on a wrong email code, and sends no SMS', async () => {
    api.post.mockImplementation(async (url: string) => {
      if (url === '/auth/registration-code/verify') {
        throw { response: { status: 422, data: { errors: { otp_code: ['Invalid or expired code. 4 attempt(s) remaining.'] } } } }
      }
      return { email: 'x', retry_after: 60, expires_in_minutes: 10 }
    })
    renderSignUp()
    fillValidTourist()
    fireEvent.click(screen.getByRole('button', { name: /Create account/ }))
    await screen.findByRole('heading', { level: 1, name: 'Check your email' })
    fireEvent.change(screen.getByLabelText('Verification code'), { target: { value: '000000' } })
    fireEvent.click(screen.getByRole('button', { name: /Verify email/ }))

    expect(await screen.findByRole('alert')).toHaveTextContent('Invalid or expired code. 4 attempt(s) remaining.')
    expect(screen.getByRole('heading', { level: 1, name: 'Check your email' })).toBeInTheDocument()
    expect(api.post).not.toHaveBeenCalledWith('/auth/registration-mobile-code', expect.anything())
    expect(registerUser).not.toHaveBeenCalled()
  })

  it('stays on the phone step on a wrong SMS code', async () => {
    registerUser.mockRejectedValue({ response: { status: 422, data: { errors: { mobile_otp_code: ['The SMS code is invalid or has expired. Please request a new code.'] } } } })
    renderSignUp()
    fillValidTourist()
    fireEvent.click(screen.getByRole('button', { name: /Create account/ }))
    await enterBothCodes('123456', '000000')

    expect(await screen.findByRole('alert')).toHaveTextContent('The SMS code is invalid or has expired.')
    expect(screen.getByRole('heading', { level: 1, name: 'Check your phone' })).toBeInTheDocument()
    expect(screen.getByTestId('where')).toHaveTextContent('/register/verify?role=tourist')
  })

  it('an SMS outage keeps the person on the phone step with a clear message', async () => {
    api.post.mockImplementation(async (url: string) => {
      if (url === '/auth/registration-mobile-code') {
        throw { response: { status: 503, data: { message: 'Mobile verification is temporarily unavailable. Please try again later.' } } }
      }
      return { email: 'x', retry_after: 60, expires_in_minutes: 10 }
    })
    renderSignUp()
    fillValidTourist()
    fireEvent.click(screen.getByRole('button', { name: /Create account/ }))
    await screen.findByRole('heading', { level: 1, name: 'Check your email' })
    fireEvent.change(screen.getByLabelText('Verification code'), { target: { value: '123456' } })
    fireEvent.click(screen.getByRole('button', { name: /Verify email/ }))

    expect(await screen.findByRole('alert')).toHaveTextContent('Mobile verification is temporarily unavailable.')
    expect(screen.getByRole('heading', { level: 1, name: 'Check your phone' })).toBeInTheDocument()
    expect(screen.getByLabelText('SMS code')).toBeDisabled()
    expect(screen.getByRole('button', { name: 'Send SMS code' })).toBeEnabled()
    expect(registerUser).not.toHaveBeenCalled()
  })

  it('an SMS limit (429) shows the server message and holds Resend SMS for its wait (F1, S9-1)', async () => {
    api.post.mockImplementation(async (url: string) => {
      if (url === '/auth/registration-mobile-code') {
        throw { response: { status: 429, data: { message: 'Many verification texts are being sent right now. Please try again in 45 minute(s).', retry_after: 2700 } } }
      }
      return { email: 'x', retry_after: 60, expires_in_minutes: 10 }
    })
    renderSignUp()
    fillValidTourist()
    fireEvent.click(screen.getByRole('button', { name: /Create account/ }))
    await screen.findByRole('heading', { level: 1, name: 'Check your email' })
    fireEvent.change(screen.getByLabelText('Verification code'), { target: { value: '123456' } })
    fireEvent.click(screen.getByRole('button', { name: /Verify email/ }))

    expect(await screen.findByRole('alert')).toHaveTextContent('Many verification texts are being sent right now.')
    expect(screen.getByRole('button', { name: 'Resend SMS in 45:00' })).toBeDisabled()
    expect(screen.queryByText(/Too many failed attempts/)).not.toBeInTheDocument()
  })

  it('going back creates nothing and restores every detail, including the password', async () => {
    renderSignUp()
    fillValidTourist()
    fireEvent.click(screen.getByRole('button', { name: /Create account/ }))
    await screen.findByRole('heading', { level: 1, name: 'Check your email' })
    fireEvent.click(screen.getByRole('button', { name: /Change email or details/ }))

    expect(await screen.findByRole('heading', { level: 1, name: 'Create your account' })).toBeInTheDocument()
    expect(registerUser).not.toHaveBeenCalled()
    expect(screen.getByLabelText('Email')).toHaveValue('juan@gmail.com')
    expect(screen.getByLabelText('Password')).toHaveValue('Abcdefg1!')
    // Restored from memory only: the browser draft still has no password.
    expect(localStorage.getItem('form-draft:register-tourist') ?? '').not.toContain('Abcdefg1!')
  })

  it('opening the code page directly (or after a refresh) asks for the form again', () => {
    renderSignUp('/register/verify?role=tourist')
    expect(screen.getByRole('heading', { level: 1, name: 'Check your email' })).toBeInTheDocument()
    expect(screen.getByText('Please fill in the sign-up form again')).toBeInTheDocument()
    expect(screen.queryByLabelText('Verification code')).not.toBeInTheDocument()
    expect(screen.getByRole('link', { name: /Back to sign-up/ })).toHaveAttribute('href', '/register?role=tourist')
  })

  it('rejects non-Gmail addresses before submitting tourist registration', async () => {
    renderSignUp()
    const fill = (label: string, value: string) => fireEvent.change(screen.getByLabelText(label), { target: { value } })
    fill('First name', 'Juan')
    fill('Last name', 'Dela Cruz')
    fill('Birthdate', '2000-05-01')
    fill('Email', 'juan@example.com')
    fill('Mobile number', '09171234567')
    fill('Password', 'Abcdefg1!')
    fill('Confirm password', 'Abcdefg1!')
    fireEvent.click(screen.getByRole('button', { name: /Create account/ }))

    expect(await screen.findByText('Tourist accounts require a Gmail address ending in @gmail.com')).toBeInTheDocument()
    expect(registerUser).not.toHaveBeenCalled()
  })

  it('shows a server error in the banner and sends no code', async () => {
    api.post.mockRejectedValue({ response: { status: 422, data: { errors: { email: ['This email is already registered.'] } } } })
    renderSignUp()
    fillValidTourist()
    fireEvent.click(screen.getByRole('button', { name: /Create account/ }))
    expect(await screen.findByRole('alert')).toHaveTextContent('This email is already registered.')
    expect(screen.queryByRole('heading', { name: 'Check your email' })).not.toBeInTheDocument()
    expect(registerUser).not.toHaveBeenCalled()
  })

  // Stage 3: age, birthdate and mobile rules; passwords stay out of the draft.
  it('rejects a tourist under 13 and a future birthdate, and caps the date picker', async () => {
    renderSignUp()
    expect(screen.getByLabelText('Birthdate')).toHaveAttribute('max', latestBirthdate(13))
    fillValidTourist()
    fireEvent.change(screen.getByLabelText('Birthdate'), { target: { value: `${new Date().getFullYear() - 12}-01-01` } })
    fireEvent.click(screen.getByRole('button', { name: /Create account/ }))
    expect(await screen.findByText('You must be at least 13 years old to register')).toBeInTheDocument()

    fireEvent.change(screen.getByLabelText('Birthdate'), { target: { value: `${new Date().getFullYear() + 1}-01-01` } })
    fireEvent.click(screen.getByRole('button', { name: /Create account/ }))
    expect(await screen.findByText('Birthdate cannot be in the future')).toBeInTheDocument()
    expect(api.post).not.toHaveBeenCalled()
  })

  it('rejects a non-Philippine mobile number and sends a valid one as 09XXXXXXXXX', async () => {
    registerUser.mockResolvedValue({ role: 'tourist', email: 'juan@gmail.com' })
    renderSignUp()
    fillValidTourist()
    fireEvent.change(screen.getByLabelText('Mobile number'), { target: { value: '12345678901' } })
    fireEvent.click(screen.getByRole('button', { name: /Create account/ }))
    expect(await screen.findByText('Enter a valid Philippine mobile number (09XXXXXXXXX or +639XXXXXXXXX)')).toBeInTheDocument()
    expect(api.post).not.toHaveBeenCalled()

    fireEvent.change(screen.getByLabelText('Mobile number'), { target: { value: '+63 917-123-4567' } })
    fireEvent.click(screen.getByRole('button', { name: /Create account/ }))
    await enterBothCodes()
    await waitFor(() => expect(registerUser).toHaveBeenCalledTimes(1))
    expect((registerUser.mock.calls[0]![0] as FormData).get('mobile_number')).toBe('09171234567')
  })

  it('saves a draft without the password or the code', async () => {
    renderSignUp()
    fillValidTourist()
    // Sign-up drafts are kept in localStorage, so they survive a refresh.
    await waitFor(() => expect(localStorage.getItem('form-draft:register-tourist')).toContain('Juan'), { timeout: 3000 })
    const draft = localStorage.getItem('form-draft:register-tourist') ?? ''
    expect(draft).not.toContain('Abcdefg1!')
    expect(draft).not.toContain('password')
  })

  // Errors show while typing, names get capitals, required fields are marked.
  it('shows age, mobile and email problems as soon as they are typed, before any click', async () => {
    renderSignUp()
    fireEvent.change(screen.getByLabelText('Birthdate'), { target: { value: `${new Date().getFullYear() - 10}-06-01` } })
    expect(await screen.findByText('You must be at least 13 years old to register')).toBeInTheDocument()

    fireEvent.change(screen.getByLabelText('Mobile number'), { target: { value: '0817' } })
    expect(await screen.findByText('Enter a valid Philippine mobile number (09XXXXXXXXX or +639XXXXXXXXX)')).toBeInTheDocument()

    fireEvent.change(screen.getByLabelText('Email'), { target: { value: 'juan@yahoo' } })
    expect(await screen.findByText('Please enter a valid email')).toBeInTheDocument()

    fireEvent.change(screen.getByLabelText('First name'), { target: { value: 'Juan2' } })
    expect(await screen.findByText('Use letters only (spaces, hyphens, apostrophes and periods are allowed)')).toBeInTheDocument()

    // Fixing a field clears its message right away.
    fireEvent.change(screen.getByLabelText('Mobile number'), { target: { value: '09171234567' } })
    await waitFor(() => expect(screen.queryByText('Enter a valid Philippine mobile number (09XXXXXXXXX or +639XXXXXXXXX)')).not.toBeInTheDocument())
    expect(api.post).not.toHaveBeenCalled()
  })

  it('capitalizes the first letter of each name as it is typed', () => {
    renderSignUp()
    fireEvent.change(screen.getByLabelText('First name'), { target: { value: 'juan carlos' } })
    fireEvent.change(screen.getByLabelText('Middle name (optional)'), { target: { value: 'santos' } })
    fireEvent.change(screen.getByLabelText('Last name'), { target: { value: 'dela cruz' } })
    expect(screen.getByLabelText('First name')).toHaveValue('Juan Carlos')
    expect(screen.getByLabelText('Middle name (optional)')).toHaveValue('Santos')
    expect(screen.getByLabelText('Last name')).toHaveValue('Dela Cruz')
  })

  it('marks required fields with a * and aria-required, optional ones without', () => {
    renderSignUp()
    expect(screen.getByText(/Fields marked/)).toHaveTextContent('Fields marked * are required.')
    for (const name of ['First name', 'Last name', 'Birthdate', 'Email', 'Mobile number', 'Password', 'Confirm password']) {
      const input = screen.getByLabelText(name)
      expect(input).toHaveAttribute('aria-required', 'true')
      expect(document.querySelector(`label[for="${input.id}"]`)!.className).toContain("after:content-['*']")
    }
    const middle = screen.getByLabelText('Middle name (optional)')
    expect(middle).not.toHaveAttribute('aria-required')
    expect(document.querySelector('label[for="middle_name"]')!.className).not.toContain("after:content-['*']")
  })
})
