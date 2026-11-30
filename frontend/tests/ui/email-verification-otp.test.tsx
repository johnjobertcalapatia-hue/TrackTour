import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import VerifyEmailPage from '@/features/auth/pages/VerifyEmailPage'

const mocks = vi.hoisted(() => ({
  post: vi.fn(),
  fetchUser: vi.fn(),
  logout: vi.fn(),
}))

vi.mock('@/shared/services/api', () => ({ post: mocks.post }))
vi.mock('@/features/auth/services/auth-store', () => ({
  useAuthStore: () => ({
    user: {
      id: 8,
      email: 'owner@example.com',
      role: 'business_owner',
      email_verified_at: null,
    },
    fetchUser: mocks.fetchUser,
    logout: mocks.logout,
  }),
}))

function LocationProbe() {
  const location = useLocation()
  return <div data-testid="current-path">{location.pathname}</div>
}

function renderPage() {
  return render(
    <MemoryRouter initialEntries={['/verify-email']}>
      <LocationProbe />
      <Routes>
        <Route path="/verify-email" element={<VerifyEmailPage />} />
        <Route path="*" element={<div>Other route</div>} />
      </Routes>
    </MemoryRouter>,
  )
}

describe('email verification OTP page', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mocks.post.mockResolvedValue({ retry_after: 0 })
    mocks.fetchUser.mockResolvedValue(undefined)
  })

  it('requests a code and submits the entered code before navigating', async () => {
    renderPage()

    await waitFor(() => {
      expect(mocks.post).toHaveBeenCalledWith('/email/verification-notification')
    })
    expect(await screen.findByText('owner@example.com')).toBeInTheDocument()

    fireEvent.change(screen.getByLabelText('Six-digit email verification code'), {
      target: { value: '123456' },
    })
    fireEvent.click(screen.getByRole('button', { name: 'Verify Email' }))

    await waitFor(() => {
      expect(mocks.post).toHaveBeenCalledWith('/email/verification-otp', { otp_code: '123456' })
      expect(mocks.fetchUser).toHaveBeenCalled()
      expect(screen.getByTestId('current-path')).not.toHaveTextContent('/verify-email')
    })
  })

  it('uses the tokenless verification-link flow for tourist accounts', async () => {
    render(
      <MemoryRouter initialEntries={['/verify-email?mode=link&sent=1']}>
        <Routes>
          <Route path="/verify-email" element={<VerifyEmailPage />} />
        </Routes>
      </MemoryRouter>,
    )

    expect(await screen.findByText('A verification link was sent. Check your Gmail inbox and spam folder.')).toBeInTheDocument()
    expect(mocks.post).not.toHaveBeenCalledWith('/email/verification-notification')

    fireEvent.change(screen.getByLabelText('Gmail address'), { target: { value: 'tourist@gmail.com' } })
    fireEvent.click(screen.getByRole('button', { name: 'Resend verification link' }))

    await waitFor(() => {
      expect(mocks.post).toHaveBeenCalledWith('/email/verification-link', { email: 'tourist@gmail.com' })
    })
    expect(await screen.findByText(/If an unverified tourist account exists/)).toBeInTheDocument()
  })

  it('shows successful link verification without requiring a session token', () => {
    render(
      <MemoryRouter initialEntries={['/verify-email?mode=link&verified=1']}>
        <Routes>
          <Route path="/verify-email" element={<VerifyEmailPage />} />
        </Routes>
      </MemoryRouter>,
    )

    expect(screen.getByRole('heading', { name: 'Email verified' })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Sign In' })).toHaveAttribute('href', '/login')
    expect(mocks.post).not.toHaveBeenCalled()
  })

  it('shows API validation failures without leaving the verification page', async () => {
    mocks.post
      .mockResolvedValueOnce({ retry_after: 0 })
      .mockRejectedValueOnce({ response: { data: { message: 'Invalid or expired verification code.' } } })
    renderPage()

    await waitFor(() => expect(mocks.post).toHaveBeenCalledWith('/email/verification-notification'))
    fireEvent.change(screen.getByLabelText('Six-digit email verification code'), {
      target: { value: '000000' },
    })
    fireEvent.click(screen.getByRole('button', { name: 'Verify Email' }))

    expect(await screen.findByText('Invalid or expired verification code.')).toBeInTheDocument()
    expect(screen.getByTestId('current-path')).toHaveTextContent('/verify-email')
  })
})
