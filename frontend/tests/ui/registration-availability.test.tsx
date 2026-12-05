import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

/**
 * Sign-up forms (2026-12-05): an email or mobile number that is already
 * registered shows its red message under the field while the form is filled
 * in, and blocks going on, so nobody reaches the code step only to be sent
 * back to change it. Tourist, business owner and rider.
 */
const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@/shared/services/api', () => ({ ...api, API_BASE_URL: 'http://localhost/api', default: api, apiErrorMessage: (_e: unknown, f: string) => f }))

import RegisterPage from '@/features/auth/pages/RegisterPage'
import RiderRegisterPage from '@/features/auth/pages/RiderRegisterPage'
import { usePendingRegistration } from '@/features/auth/services/pending-registration'

const TAKEN_EMAIL = 'taken@gmail.com'
const TAKEN_MOBILE = '09170000000'
// One number, one account (2026-12-05): the same message for every role.
const MOBILE_TAKEN = 'This mobile number is already registered.'

function Where() {
  const loc = useLocation()
  return <output data-testid="where">{loc.pathname}</output>
}

function renderAt(path: string) {
  return render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <MemoryRouter initialEntries={[path]}>
        <Routes>
          <Route path="/register" element={<RegisterPage />} />
          <Route path="/register/rider" element={<RiderRegisterPage />} />
          <Route path="/register/verify" element={<p>Code page</p>} />
        </Routes>
        <Where />
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

const fill = (label: string, value: string) => fireEvent.change(screen.getByLabelText(label), { target: { value } })
const codeRequests = () => api.post.mock.calls.filter(([url]) => url === '/auth/registration-code')

beforeEach(() => {
  vi.clearAllMocks()
  localStorage.clear()
  sessionStorage.clear()
  usePendingRegistration.getState().clear()
  api.get.mockImplementation((url: string) => Promise.resolve(url === '/municipalities'
    ? [{ id: 1, name: 'Bansud', province: 'Oriental Mindoro', slug: 'bansud', barangays: [{ id: 11, name: 'Poblacion' }] }]
    : {}))
  api.post.mockImplementation(async (url: string, body: Record<string, string>) => {
    if (url === '/auth/check-email') return { available: body.email !== TAKEN_EMAIL }
    if (url === '/auth/check-mobile') {
      const taken = body.mobile_number === TAKEN_MOBILE
      return { available: !taken, message: taken ? MOBILE_TAKEN : null }
    }
    return { email: 'x', retry_after: 60, expires_in_minutes: 10 }
  })
})

describe('Sign-up: taken email or mobile number', () => {
  it('tourist: shows both messages under their fields while typing and sends no code', async () => {
    renderAt('/register')
    fill('First name', 'Juan'); fill('Last name', 'Dela Cruz'); fill('Birthdate', '2000-05-01')
    fill('Email', TAKEN_EMAIL); fill('Mobile number', TAKEN_MOBILE)
    fill('Password', 'Abcdefg1!'); fill('Confirm password', 'Abcdefg1!')

    expect(await screen.findByText('This email is already registered.')).toBeInTheDocument()
    expect(await screen.findByText(MOBILE_TAKEN)).toBeInTheDocument()
    expect(api.post).toHaveBeenCalledWith('/auth/check-mobile', { role: 'tourist', mobile_number: TAKEN_MOBILE })

    // Editing another field keeps them; submitting is refused on the form.
    fill('First name', 'Juana')
    fireEvent.click(screen.getByRole('button', { name: /Create account/ }))
    await waitFor(() => expect(screen.getByText(MOBILE_TAKEN)).toBeInTheDocument())
    expect(screen.getByText('This email is already registered.')).toBeInTheDocument()
    expect(codeRequests()).toHaveLength(0)
    expect(screen.getByTestId('where')).toHaveTextContent('/register')

    // A different number clears its message; the form then goes on.
    fill('Mobile number', '09171234567')
    fill('Email', 'juan@gmail.com')
    await waitFor(() => expect(screen.queryByText(MOBILE_TAKEN)).not.toBeInTheDocument())
    expect(screen.queryByText('This email is already registered.')).not.toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: /Create account/ }))
    await waitFor(() => expect(screen.getByTestId('where')).toHaveTextContent('/register/verify'))
  })

  it('tourist: a number the server refuses at submit stays marked under its field', async () => {
    api.post.mockImplementation(async (url: string) => {
      if (url === '/auth/check-email' || url === '/auth/check-mobile') return { available: true }
      throw { response: { status: 422, data: { message: MOBILE_TAKEN, errors: { mobile_number: [MOBILE_TAKEN] } } } }
    })
    renderAt('/register')
    fill('First name', 'Juan'); fill('Last name', 'Dela Cruz'); fill('Birthdate', '2000-05-01')
    fill('Email', 'juan@gmail.com'); fill('Mobile number', '09171234567')
    fill('Password', 'Abcdefg1!'); fill('Confirm password', 'Abcdefg1!')
    fireEvent.click(screen.getByRole('button', { name: /Create account/ }))

    expect((await screen.findAllByText(MOBILE_TAKEN)).length).toBeGreaterThan(0)
    fill('First name', 'Juana')
    await waitFor(() => expect(screen.getByLabelText('Mobile number')).toHaveAttribute('aria-invalid', 'true'))
    expect(screen.getByTestId('where')).toHaveTextContent('/register')
  })

  it('business owner: a taken number keeps the owner on the first step', async () => {
    renderAt('/register?role=business_owner')
    fill('First name', 'Maria'); fill('Last name', 'Santos'); fill('Birthdate', '1990-03-15')
    fill('Sex', 'female'); fill('Nationality', 'Filipino')
    fill('Email', 'maria@example.com'); fill('Mobile number', TAKEN_MOBILE)

    expect(await screen.findByText(MOBILE_TAKEN)).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: /^Next/ }))
    await waitFor(() => expect(screen.getByText(MOBILE_TAKEN)).toBeInTheDocument())
    expect(screen.getByLabelText('Mobile number')).toBeInTheDocument()
    expect(screen.getByRole('list', { name: 'Registration steps' }).querySelector('[aria-current="step"]')).toHaveTextContent('About you')
  })

  it('rider: a taken number shows under the field before any code is sent', async () => {
    renderAt('/register/rider')
    fill('First name', 'Juan'); fill('Last name', 'Dela Cruz'); fill('Birthdate', '1990-05-01')
    await waitFor(() => expect(screen.getByRole('option', { name: 'Bansud' })).toBeInTheDocument())
    fill('Municipality', '1')
    await waitFor(() => expect(screen.getByRole('option', { name: 'Poblacion' })).toBeInTheDocument())
    fill('Barangay', '11'); fill('Street / Sitio / Purok', 'Purok 3')
    fireEvent.click(screen.getByRole('button', { name: /Next: Contact/ }))
    await screen.findByLabelText('Email')
    fill('Email', 'juan@example.com'); fill('Mobile number', TAKEN_MOBILE)

    expect(await screen.findByText('This mobile number is already registered.')).toBeInTheDocument()
    expect(api.post).toHaveBeenCalledWith('/auth/check-mobile', { role: 'rider', mobile_number: TAKEN_MOBILE })
    expect(codeRequests()).toHaveLength(0)
  })
})
