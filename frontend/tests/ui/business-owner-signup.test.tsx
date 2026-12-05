import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

/**
 * Business owner sign-up (/register?role=business_owner, 2026-11-24 redesign):
 * the sign-in layout with five steps; Next checks the current step (fields
 * and the required ID photos), the photos follow the server's rules (JPG, PNG
 * or PDF, 5 MB). Submitting emails a code first; the account is created only
 * once that code is entered.
 */
const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@/shared/services/api', () => ({ ...api, API_BASE_URL: 'http://localhost/api', default: api }))

import RegisterPage from '@/features/auth/pages/RegisterPage'
import { useAuthStore } from '@/features/auth/services/auth-store'
import RegisterVerifyPage from '@/features/auth/pages/RegisterVerifyPage'
import { usePendingRegistration } from '@/features/auth/services/pending-registration'
import { latestBirthdate } from '@/features/auth/services/registration-rules'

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

function renderSignUp() {
  return render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <MemoryRouter initialEntries={['/register?role=business_owner']}>
        <Routes>
          <Route path="/register" element={<RegisterPage />} />
          <Route path="/register/verify" element={<RegisterVerifyPage />} />
          <Route path="/business-owner/account-status" element={<p>Account status page</p>} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

const fill = (label: string | RegExp, value: string) => fireEvent.change(screen.getByLabelText(label), { target: { value } })
const next = () => fireEvent.click(screen.getByRole('button', { name: /^Next/ }))
const currentStep = () => screen.getByRole('list', { name: 'Registration steps' }).querySelector('[aria-current="step"]')
const file = (name: string, type: string, bytes = 10) => new File([new Uint8Array(bytes)], name, { type })

async function fillAboutYou() {
  fill('First name', 'Maria'); fill('Last name', 'Santos'); fill('Birthdate', '1990-03-15')
  fill('Sex', 'female'); fill('Nationality', 'Filipino')
  fill('Email', 'maria@example.com'); fill('Mobile number', '09171234567')
  next()
  await waitFor(() => expect(currentStep()).toHaveTextContent('Address'))
}

beforeEach(() => {
  vi.clearAllMocks()
  localStorage.clear()
  sessionStorage.clear()
  URL.createObjectURL = vi.fn(() => 'blob:preview')
  URL.revokeObjectURL = vi.fn()
  api.get.mockImplementation(async (url: string) => (url === '/municipalities'
    ? [{ id: 1, name: 'Bansud', slug: 'bansud', province: 'Oriental Mindoro', barangays: [{ id: 10, name: 'Poblacion' }] }]
    : {}))
  api.post.mockImplementation(async (url: string) => (url === '/auth/registration-mobile-code'
    ? { mobile_number: '0917•••4567', retry_after: 60, expires_in_minutes: 5 }
    : { email: 'x', retry_after: 60, expires_in_minutes: 10 }))
  useAuthStore.setState({ register: registerUser } as never)
  usePendingRegistration.getState().clear()
})

describe('Business owner sign-up', () => {
  it('uses the sign-in layout with a five-step indicator', () => {
    renderSignUp()
    expect(screen.getByRole('heading', { level: 1, name: 'Register your business account' })).toBeInTheDocument()
    expect(screen.getByTestId('login-background-video')).toBeInTheDocument()
    expect(within(screen.getByRole('list', { name: 'Registration steps' })).getAllByRole('listitem').map((li) => li.textContent?.replace(/\s*\(.*\)/, ''))).toEqual(['About you', 'Address', 'ID check', 'Password', 'Review'])
    expect(currentStep()).toHaveTextContent('About you')
    expect(screen.queryByRole('button', { name: /Back/ })).not.toBeInTheDocument()
  })

  it('Next checks the current step before moving on', async () => {
    renderSignUp()
    next()
    expect(await screen.findByText('First name is required')).toBeInTheDocument()
    expect(screen.getByText('Sex is required')).toBeInTheDocument()
    expect(currentStep()).toHaveTextContent('About you')
    expect(screen.getByLabelText('First name')).toHaveAttribute('aria-invalid', 'true')
  })

  it('walks through every step and submits with the ID photos', async () => {
    registerUser.mockResolvedValue({ role: 'business_owner', email: 'maria@example.com' })
    renderSignUp()
    await fillAboutYou()

    // Address: the only province is chosen; the barangay waits for the
    // municipality; nothing is ever written into the street field.
    expect(screen.getByLabelText('Country')).toHaveValue('Philippines')
    await waitFor(() => expect(screen.getByLabelText('Province')).toHaveValue('Oriental Mindoro'))
    expect(screen.getByLabelText('Barangay')).toBeDisabled()
    await waitFor(() => expect(within(screen.getByLabelText('Municipality')).getByRole('option', { name: 'Bansud' })).toBeInTheDocument())
    fill('Municipality', '1')
    fill('Barangay', 'Poblacion')
    expect(screen.getByLabelText('Street / Sitio / Purok')).toHaveValue('')
    next()
    expect(await screen.findByText('Street, sitio or purok is required')).toBeInTheDocument()
    fill(/House No/, '12')
    fill('Street / Sitio / Purok', 'Purok 2')
    fill(/ZIP Code/, '12a')
    next()
    expect(await screen.findByText('Enter a 4-digit ZIP code')).toBeInTheDocument()
    fill(/ZIP Code/, '1234')
    expect(screen.getByTestId('owner-full-address')).toHaveTextContent('12, Purok 2, Poblacion, Bansud, Oriental Mindoro, 1234, Philippines')
    next()
    await waitFor(() => expect(currentStep()).toHaveTextContent('ID check'))

    // ID: the front and the selfie are required; files follow the server's rules.
    fill('ID type', 'national_id'); fill('ID number', 'PSN-1234')
    next()
    expect(await screen.findByText('Upload the front of your ID.')).toBeInTheDocument()
    expect(screen.getByText('Upload a selfie holding your ID.')).toBeInTheDocument()
    expect(currentStep()).toHaveTextContent('ID check')
    fireEvent.change(screen.getByLabelText('Front of ID'), { target: { files: [file('front.webp', 'image/webp')] } })
    expect(screen.getByText('Use a JPG, PNG or PDF file.')).toBeInTheDocument()
    fireEvent.change(screen.getByLabelText('Front of ID'), { target: { files: [file('big.png', 'image/png', 5 * 1024 * 1024 + 1)] } })
    expect(screen.getByText('The file must be 5 MB or smaller.')).toBeInTheDocument()
    fireEvent.change(screen.getByLabelText('Front of ID'), { target: { files: [file('front.png', 'image/png')] } })
    fireEvent.change(screen.getByLabelText('Selfie holding your ID'), { target: { files: [file('selfie.pdf', 'application/pdf')] } })
    expect(screen.getByRole('img', { name: 'Front of ID preview' })).toBeInTheDocument()
    expect(screen.getByText('selfie.pdf')).toBeInTheDocument()
    next()
    await waitFor(() => expect(currentStep()).toHaveTextContent('Password'))

    fill('Password', 'Abcdefg1!'); fill('Confirm password', 'Abcdefg1!')
    next()
    await waitFor(() => expect(currentStep()).toHaveTextContent('Review'))

    // Review, with Edit going back to a step.
    expect(screen.getByRole('region', { name: 'About you' })).toHaveTextContent('Maria Santos')
    expect(screen.getByRole('region', { name: 'Address' })).toHaveTextContent('12, Purok 2, Poblacion, Bansud, Oriental Mindoro, 1234, Philippines')
    expect(screen.getByRole('region', { name: 'ID check' })).toHaveTextContent('National ID · PSN-1234')
    expect(screen.getByRole('region', { name: 'ID check' })).toHaveTextContent('Not uploaded (optional)')

    fireEvent.click(screen.getByRole('button', { name: /Submit for review/ }))

    // Nothing is created yet: a code goes to the email first.
    expect(await screen.findByRole('heading', { level: 1, name: 'Check your email' })).toBeInTheDocument()
    expect(api.post).toHaveBeenCalledWith('/auth/registration-code', { email: 'maria@example.com', role: 'business_owner', mobile_number: '09171234567' })
    expect(screen.getByText('maria@example.com')).toBeInTheDocument()
    expect(registerUser).not.toHaveBeenCalled()

    await enterBothCodes('123456', '654321')
    await waitFor(() => expect(registerUser).toHaveBeenCalledTimes(1))
    const sent = registerUser.mock.calls[0]![0] as FormData
    expect(sent.get('otp_code')).toBe('123456')
    expect(sent.get('mobile_otp_code')).toBe('654321')
    expect(sent.get('role')).toBe('business_owner')
    expect(sent.get('government_id_number')).toBe('PSN-1234')
    // Only "House No., Street": the barangay and town are their own fields.
    expect(sent.get('house_no_street')).toBe('12, Purok 2')
    expect(sent.get('barangay')).toBe('Poblacion')
    expect(sent.get('municipality_id')).toBe('1')
    expect(sent.get('zip_code')).toBe('1234')
    expect((sent.get('valid_id_front') as File).name).toBe('front.png')
    expect((sent.get('selfie_holding_id') as File).name).toBe('selfie.pdf')
    expect(sent.get('valid_id_back')).toBeNull()
    expect(await screen.findByText('Account status page')).toBeInTheDocument()
  })

  it('Back keeps what was typed', async () => {
    renderSignUp()
    await fillAboutYou()
    fireEvent.click(screen.getByRole('button', { name: /Back/ }))
    expect(currentStep()).toHaveTextContent('About you')
    expect(screen.getByLabelText('First name')).toHaveValue('Maria')
  })

  // Stage 3: business owners must be 18 or older; the date picker is capped.
  it('rejects a business owner under 18 on the first step', async () => {
    renderSignUp()
    expect(screen.getByLabelText('Birthdate')).toHaveAttribute('max', latestBirthdate(18))
    fill('First name', 'Maria'); fill('Last name', 'Santos'); fill('Birthdate', `${new Date().getFullYear() - 17}-01-01`)
    fill('Sex', 'female'); fill('Nationality', 'Filipino')
    fill('Email', 'maria@example.com'); fill('Mobile number', '09171234567')
    next()
    expect(await screen.findByText('You must be at least 18 years old to register')).toBeInTheDocument()
    expect(currentStep()).toHaveTextContent('About you')
  })

  it('rejects a non-Philippine contact number on the first step', async () => {
    renderSignUp()
    fill('First name', 'Maria'); fill('Last name', 'Santos'); fill('Birthdate', '1990-03-15')
    fill('Sex', 'female'); fill('Nationality', 'Filipino')
    fill('Email', 'maria@example.com'); fill('Mobile number', '0817 123 4567')
    next()
    expect(await screen.findByText('Enter a valid Philippine mobile number (09XXXXXXXXX or +639XXXXXXXXX)')).toBeInTheDocument()
  })

  it('going back from the code page keeps the ID photos and the password', async () => {
    renderSignUp()
    await fillAboutYou()
    fill('Municipality', '1')
    await waitFor(() => expect(within(screen.getByLabelText('Barangay')).getByRole('option', { name: 'Poblacion' })).toBeInTheDocument())
    fill('Barangay', 'Poblacion')
    fill('Street / Sitio / Purok', 'Purok 2')
    next()
    await waitFor(() => expect(currentStep()).toHaveTextContent('ID check'))
    fill('ID type', 'national_id'); fill('ID number', 'PSN-1234')
    fireEvent.change(screen.getByLabelText('Front of ID'), { target: { files: [file('front.png', 'image/png')] } })
    fireEvent.change(screen.getByLabelText('Selfie holding your ID'), { target: { files: [file('selfie.pdf', 'application/pdf')] } })
    next()
    await waitFor(() => expect(currentStep()).toHaveTextContent('Password'))
    fill('Password', 'Abcdefg1!'); fill('Confirm password', 'Abcdefg1!')
    next()
    await waitFor(() => expect(currentStep()).toHaveTextContent('Review'))
    fireEvent.click(screen.getByRole('button', { name: /Submit for review/ }))

    await screen.findByRole('heading', { level: 1, name: 'Check your email' })
    fireEvent.click(screen.getByRole('button', { name: /Change email or details/ }))

    // Back on step 1 with the email; the photos and password are still there.
    await waitFor(() => expect(currentStep()).toHaveTextContent('About you'))
    expect(screen.getByLabelText('Email')).toHaveValue('maria@example.com')
    next(); await waitFor(() => expect(currentStep()).toHaveTextContent('Address'))
    next(); await waitFor(() => expect(currentStep()).toHaveTextContent('ID check'))
    expect(screen.getByText('selfie.pdf')).toBeInTheDocument()
    next(); await waitFor(() => expect(currentStep()).toHaveTextContent('Password'))
    expect(screen.getByLabelText('Password')).toHaveValue('Abcdefg1!')
    expect(registerUser).not.toHaveBeenCalled()
  })

  it('marks the required fields with a * and shows problems while typing', async () => {
    renderSignUp()
    for (const id of ['first_name', 'last_name', 'date_of_birth', 'sex', 'nationality', 'email', 'mobile_number']) {
      expect(document.getElementById(id)).toHaveAttribute('aria-required', 'true')
      expect(document.querySelector(`label[for="${id}"]`)!.className).toContain("after:content-['*']")
    }
    expect(document.getElementById('middle_name')).not.toHaveAttribute('aria-required')

    fill('First name', 'maria clara')
    expect(screen.getByLabelText('First name')).toHaveValue('Maria Clara')
    fill('Birthdate', `${new Date().getFullYear() - 16}-06-01`)
    expect(await screen.findByText('You must be at least 18 years old to register')).toBeInTheDocument()
    expect(currentStep()).toHaveTextContent('About you')
  })
})
