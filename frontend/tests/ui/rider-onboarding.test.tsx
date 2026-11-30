import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), del: vi.fn(), openAuthenticatedDocument: vi.fn() }))
vi.mock('@/shared/services/api', () => ({ ...api, apiErrorMessage: (_e: unknown, f = 'Request failed.') => f }))

import RiderOnboardingPage from '@/features/onboarding/pages/RiderOnboardingPage'
import BecomeRiderPage from '@/features/onboarding/pages/BecomeRiderPage'
import { RiderOnboardingGate } from '@/features/onboarding/components/RiderOnboardingGate'
import { RiderOnboardingOffice } from '@/features/onboarding/components/RiderOnboardingOffice'
import { useAuthStore } from '@/features/auth/services/auth-store'
import type { RiderOnboardingState } from '@/features/onboarding/types'
import { mvFileProblem, needsEngineCc, plateFormat, plateKey, plateProblem } from '@/features/onboarding/services/vehicle-rules'

const office = { municipality_id: 1, municipality: 'Bansud', name: 'Bansud Tourism Office', address: 'Municipal Hall, Bansud, Oriental Mindoro', phone: null, email: null, hours: 'Mon–Fri' }

const stages = (current: number): RiderOnboardingState['stages'] =>
  ['submitted', 'appointment', 'visit', 'interview', 'training', 'assessment', 'activation'].map((key, i) => ({
    key: key as RiderOnboardingState['stages'][number]['key'],
    label: ['Application submitted', 'Appointment confirmed', 'Visit Tourism Office', 'Interview and document verification', 'Actual rider training', 'Assessment and approval', 'Rider account activation'][i]!,
    status: i < current ? 'done' : i === current ? 'current' : 'upcoming',
    detail: null,
  }))

const VEHICLE_OPTIONS: NonNullable<RiderOnboardingState['vehicle_options']> = {
  vehicles: [
    { key: 'motorcycle', label: 'Motorcycle', motorized: true, services: ['food', 'transport'], brand_group: 'two_wheel' },
    { key: 'tricycle', label: 'Tricycle', motorized: true, services: ['food', 'transport'], brand_group: 'two_wheel' },
    { key: 'car', label: 'Car', motorized: true, services: ['food', 'transport'], brand_group: 'four_wheel' },
    { key: 'van', label: 'Van', motorized: true, services: ['food', 'transport'], brand_group: 'four_wheel' },
    { key: 'bicycle', label: 'Bicycle', motorized: false, services: ['food'], brand_group: 'bicycle' },
  ],
  brands: { two_wheel: ['Honda', 'Yamaha'], four_wheel: ['Toyota'], bicycle: ['Trinx'] },
  fuel_types: { gasoline: 'Gasoline', diesel: 'Diesel', electric: 'Electric' },
  registration_statuses: { registered: 'Registered (current)', expired: 'Registration expired', in_process: 'New vehicle, registration in process' },
  plate: { min: 4, max: 8, formats: {} },
  engine_cc: { min: 49, max: 9999 },
  year: { min: 1980, max: 2027 },
}

function state(overrides: Partial<RiderOnboardingState> = {}): RiderOnboardingState {
  return {
    reference: 'TT-RIDER-2026-00125',
    account_status: 'pending_review',
    rejection_remarks: null,
    office,
    application: {
      submitted: false, submitted_at: null, requested_services: [], vehicle_type: null, vehicle_make: null, vehicle_model: null,
      vehicle_plate_number: null, vehicle_year: null, license_number: null, license_expiry: null,
      // Phase A (2026-11-30): separate OR and CR, and a vehicle photo.
      documents: [
        { key: 'drivers_license_front', name: "Driver's license (front)", uploaded: false, required: true },
        { key: 'drivers_license_back', name: "Driver's license (back)", uploaded: false, required: true },
        { key: 'or_image', name: 'Official Receipt (OR)', uploaded: false, required: true },
        { key: 'cr_image', name: 'Certificate of Registration (CR)', uploaded: false, required: true },
        { key: 'vehicle_photo', name: 'Vehicle photo', uploaded: false, required: true },
        { key: 'temporary_plate_photo', name: 'Temporary plate photo', uploaded: false, required: false },
        { key: 'nbi_clearance', name: 'NBI or police clearance', uploaded: false, required: false },
      ],
    },
    vehicle_options: VEHICLE_OPTIONS,
    appointment: null,
    stages: stages(1),
    ...overrides,
  }
}

const slot = (id: number, time: string, remaining: number) => ({
  id, starts_at: '2026-11-19T01:00:00Z', date: '2026-11-19', time, capacity: 5, booked: 5 - remaining, remaining, status: 'open' as const,
  location_name: 'Bansud Tourism Office', location_address: 'Municipal Hall',
})

function renderAt(ui: React.ReactNode, path = '/rider/onboarding') {
  return render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <MemoryRouter initialEntries={[path]}>
        <Routes>
          <Route path="/rider/onboarding" element={ui} />
          <Route path="/rider/map" element={<p>rider map</p>} />
          <Route path="*" element={ui} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

beforeEach(() => {
  vi.clearAllMocks()
  useAuthStore.setState({ user: { id: 9, name: 'Ana', email: 'ana@example.com', role: 'rider', account_status: 'pending_review' } as never, loading: false })
})

describe('rider onboarding — applicant', () => {
  it('offers online registration and shows where interview and training happen (no walk-in registration)', () => {
    renderAt(<BecomeRiderPage />, '/become-a-rider')

    expect(screen.getByRole('heading', { level: 1, name: 'Become a TrackTour Rider' })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: /Get Started/ })).toHaveAttribute('href', '/register/rider')
    expect(screen.getByRole('link', { name: /See training locations/ })).toHaveAttribute('href', '/become-a-rider/offices')
    expect(screen.queryByText(/Walk-in Registration/)).toBeNull()
    expect(screen.getByText('Requirements verified')).toBeInTheDocument()
  })

  it('sends applicants from the rider area to onboarding', () => {
    renderAt(<RiderOnboardingGate><p>rider area</p></RiderOnboardingGate>, '/rider/earnings')
    expect(screen.queryByText('rider area')).toBeNull()
  })

  it('collects services, vehicle and documents as multipart form data', async () => {
    api.get.mockResolvedValue(state())
    api.post.mockResolvedValue(state())
    renderAt(<RiderOnboardingPage />)

    expect(await screen.findByText('Step 2 of 4')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('radio', { name: /Tricycle/ }))
    fireEvent.click(screen.getByRole('checkbox', { name: /Ride-Hailing/ }))
    fillMotorized()
    fireEvent.click(screen.getByRole('button', { name: /Continue/ }))

    const front = new File(['x'], 'front.jpg', { type: 'image/jpeg' })
    for (const [label, name] of [["Driver's license (front)", 'front.jpg'], ["Driver's license (back)", 'back.jpg'], ['Official Receipt (OR)', 'or.pdf'], ['Certificate of Registration (CR)', 'cr.jpg'], ['Vehicle photo', 'v.jpg']] as const) {
      const file = label.startsWith("Driver's license (front)") ? front : new File(['x'], name, { type: name.endsWith('.pdf') ? 'application/pdf' : 'image/jpeg' })
      fireEvent.change(screen.getByLabelText(label), { target: { files: [file] } })
    }
    fireEvent.click(screen.getByRole('button', { name: /Submit application/ }))

    await waitFor(() => expect(api.post).toHaveBeenCalled())
    const [url, body] = api.post.mock.calls[0]!
    expect(url).toBe('/rider/onboarding/application')
    const form = body as FormData
    expect(form.getAll('requested_services[]')).toEqual(['food', 'transport'])
    expect(form.get('vehicle_type')).toBe('tricycle')
    expect(form.get('vehicle_plate_number')).toBe('ABC 1234')
    expect(form.get('vehicle_engine_cc')).toBe('125')
    expect(form.get('drivers_license_front')).toBe(front)
    expect(form.get('or_cr_image')).toBeNull()
  })

  it('books an available slot and never offers a full one', async () => {
    api.get.mockImplementation((url: string) =>
      Promise.resolve(url === '/rider/onboarding/slots' ? { office, slots: [slot(11, '08:00 AM', 3), slot(12, '09:00 AM', 5), slot(13, '02:00 PM', 0)] } : state({ application: { ...state().application, submitted: true, requested_services: ['food'] } })),
    )
    api.post.mockResolvedValue({})
    renderAt(<RiderOnboardingPage />)

    expect(await screen.findByText('Step 4 of 4')).toBeInTheDocument()
    expect(await screen.findByRole('radio', { name: /02:00 PM\s*Full/ })).toBeDisabled()
    // The earliest open seat is preselected (automatic scheduling); the rider may pick another.
    const summary = screen.getByRole('complementary', { name: 'Appointment summary' })
    expect(within(summary).getByText('08:00 AM')).toBeInTheDocument()
    expect(within(summary).getByText('Earliest available')).toBeInTheDocument()
    expect(screen.getByRole('radio', { name: /08:00 AM/ })).toHaveAttribute('aria-checked', 'true')

    fireEvent.click(screen.getByRole('radio', { name: /09:00 AM\s*5 slots left/ }))
    expect(within(summary).getByText('09:00 AM')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: /Confirm Appointment/ }))

    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/rider/onboarding/appointment', { schedule_id: 12 }))
  })

  it('shows the reference, appointment and seven-step tracker after booking', async () => {
    api.get.mockResolvedValue(
      state({
        application: { ...state().application, submitted: true, requested_services: ['food'] },
        appointment: { id: 5, status: 'booked', walk_in: false, checked_in_at: null, slot: slot(12, '09:00 AM', 4) },
        stages: stages(2),
      }),
    )
    renderAt(<RiderOnboardingPage />)

    expect(await screen.findByText('TT-RIDER-2026-00125')).toBeInTheDocument()
    const tracker = screen.getByRole('list', { name: 'Onboarding progress' })
    expect(within(tracker).getAllByRole('listitem')).toHaveLength(7)
    expect(within(tracker).getByText('Visit Tourism Office').closest('li')).toHaveAttribute('aria-current', 'step')
    expect(screen.getByRole('button', { name: 'Reschedule' })).toBeInTheDocument()
  })

  it('shows the rejection reason', async () => {
    api.get.mockResolvedValue(state({ account_status: 'rejected', rejection_remarks: 'License is not valid.' }))
    renderAt(<RiderOnboardingPage />)

    expect(await screen.findByText('Your application was not approved')).toBeInTheDocument()
    expect(screen.getByText('Reason: License is not valid.')).toBeInTheDocument()
  })

  it('tells a waiting applicant they will be scheduled automatically and lists notices', async () => {
    api.get.mockResolvedValue(
      state({
        application_status: 'pending_schedule',
        application_status_label: 'Pending schedule',
        application: { ...state().application, submitted: true, requested_services: ['food'] },
        notices: [{ id: 1, title: 'Waiting for a schedule', message: 'We will schedule you automatically.', created_at: '2026-11-18T02:00:00Z' }],
      }),
    )
    renderAt(<RiderOnboardingPage />)

    expect(await screen.findByText('Waiting for an available schedule')).toBeInTheDocument()
    expect(screen.queryByText('Step 4 of 4')).toBeNull()
    expect(screen.getByText('Pending schedule')).toBeInTheDocument()
    expect(within(screen.getByLabelText('Notices')).getByText('Waiting for a schedule')).toBeInTheDocument()
  })

  it('flags an automatically scheduled appointment that needs rescheduling', async () => {
    api.get.mockResolvedValue(
      state({
        application_status: 'appointment_scheduled',
        application: { ...state().application, submitted: true, requested_services: ['food'] },
        appointment: { id: 5, status: 'booked', walk_in: false, scheduled_by: 'system', needs_reschedule: true, checked_in_at: null, slot: slot(12, '09:00 AM', 4) },
        stages: stages(2),
      }),
    )
    renderAt(<RiderOnboardingPage />)

    expect(await screen.findByText('Your appointment date is no longer available')).toBeInTheDocument()
    expect(screen.getByText('Scheduled automatically at the earliest available time.')).toBeInTheDocument()
  })
})

const applicant = {
  id: 9, name: 'Ana Cruz', email: 'ana@example.com', phone: '09171234567', account_status: 'pending_review', reference: 'TT-RIDER-2026-00009',
  requested_services: ['food', 'transport'], vehicle_type: 'motorcycle', application_submitted: true,
  current_stage: { key: 'visit', label: 'Visit Tourism Office', status: 'current' as const }, appointment: null, registered_at: '2026-11-10T00:00:00Z',
}

const evaluation = (over: Record<string, unknown> = {}) => ({
  requested_services: ['food', 'transport'],
  checklist: [
    { key: 'identification', label: 'Valid identification', verified: null },
    { key: 'drivers_license', label: "Driver's license", verified: null },
    { key: 'vehicle_documents', label: 'Vehicle documents', verified: null },
    { key: 'profile', label: 'Profile information', verified: null },
  ],
  interview: null, assessment: null, eligible_services: [], eligibility: [], decisions: [],
  ...over,
})

function detail(over: { application_status?: string; appointment?: unknown; stages?: unknown; evaluation?: unknown } = {}) {
  return {
    applicant: {
      ...applicant, application_status: over.application_status ?? 'appointment_scheduled',
      vehicle: { type: 'motorcycle', plate_number: 'ABC 1234', make: null, model: null, license_number: 'N01', license_expiry: '2028-01-01' }, missing_documents: [], documents: [],
    },
    appointment: over.appointment ?? { id: 5, status: 'booked', walk_in: false, checked_in_at: null, slot: slot(12, '09:00 AM', 4) },
    stages: over.stages ?? stages(2),
    evaluation: over.evaluation ?? evaluation(),
    history: { interviews: [], attendance: [], assessments: [] },
  }
}

function monthOf(month: string) {
  const [y, m] = month.split('-').map(Number) as [number, number]
  const days = Array.from({ length: 28 }, (_, i) => {
    const d = new Date(Date.UTC(y, m - 1, i + 1))
    return {
      date: d.toISOString().slice(0, 10), weekday: d.getUTCDay() || 7, past: false, schedulable: true, overridden: false,
      trainer_available: true, interviewer_available: true, notes: null, booked: i === 19 ? 2 : 0, affected: 0,
    }
  })
  return { office, month, days, summary: { available_days: 28, unavailable_days: 0, affected_appointments: 0, pending_schedule: 1 } }
}

function mockOffice(applicantDetail: ReturnType<typeof detail>) {
  api.get.mockImplementation((url: string, config?: { params?: Record<string, string> }) => {
    if (url === '/onboarding-office/appointments') {
      return Promise.resolve({ date: '2026-11-19', sessions: [{ ...slot(12, '09:00 AM', 4), appointments: [{ id: 5, status: 'booked', walk_in: false, applicant }] }] })
    }
    if (url === '/onboarding-office/schedules') return Promise.resolve({ office, slots: [slot(12, '09:00 AM', 4)] })
    if (url === '/onboarding-office/availability') return Promise.resolve(monthOf(config?.params?.month ?? '2026-11'))
    if (url === '/onboarding-office/affected') return Promise.resolve([])
    return Promise.resolve(applicantDetail)
  })
}

describe('rider onboarding — Tourism Office', () => {
  it('checks in a booked applicant from the day list', async () => {
    mockOffice(detail())
    api.post.mockResolvedValue({})
    renderAt(<RiderOnboardingOffice />, '/municipal/onboarding')

    fireEvent.click(await screen.findByRole('button', { name: /Ana Cruz/ }))
    fireEvent.click(await screen.findByRole('button', { name: 'Check in' }))
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/onboarding-office/applicants/9/check-in', {}))
  })

  it('has no session posting — the office marks a date unavailable and reviews affected appointments', async () => {
    mockOffice(detail())
    api.put.mockResolvedValue({ schedulable: false, affected: [{ ...applicant, appointment: { id: 5, status: 'booked', walk_in: false, checked_in_at: null, slot: slot(12, '09:00 AM', 4) } }], scheduled_from_pending: 0 })
    api.post.mockResolvedValue({ moved: 1, unplaced: 0 })
    renderAt(<RiderOnboardingOffice />, '/admin/rider-onboarding')

    fireEvent.click(await screen.findByRole('tab', { name: /Training availability/ }))
    expect(screen.queryByRole('button', { name: /Add sessions/ })).toBeNull()
    const days = await screen.findAllByRole('button', { name: /2 booked/ })
    fireEvent.click(days[0]!)

    expect(screen.getByRole('button', { name: /Save availability/ })).toBeDisabled()
    const trainer = screen.getByRole('switch', { name: 'Trainer available' })
    expect(trainer).toHaveAttribute('aria-checked', 'true')
    fireEvent.click(trainer)
    expect(trainer).toHaveAttribute('aria-checked', 'false')
    expect(screen.getByText(/will need rescheduling\. They will not change automatically/)).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: /Save availability/ }))

    await waitFor(() =>
      expect(api.put).toHaveBeenCalledWith(expect.stringMatching(/^\/onboarding-office\/availability\/\d{4}-\d{2}-20$/), {
        trainer_available: false, interviewer_available: true, notes: null,
      }),
    )
    const warning = await screen.findByRole('region', { name: 'Affected appointments' })
    expect(within(warning).getByText(/Ana Cruz/)).toBeInTheDocument()
    fireEvent.click(within(warning).getByRole('button', { name: /Reschedule all/ }))
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/onboarding-office/affected/reschedule', { date: undefined }))
  })

  it('records an itemised training assessment for the requested services', async () => {
    mockOffice(detail({
      application_status: 'training_completed',
      appointment: { id: 5, status: 'checked_in', walk_in: false, checked_in_at: '2026-11-19T01:05:00Z', slot: slot(12, '09:00 AM', 4) },
      stages: stages(5),
      evaluation: evaluation({ interview: { result: 'passed', notes: null } }),
    }))
    api.post.mockResolvedValue({})
    renderAt(<RiderOnboardingOffice />, '/municipal/onboarding')

    fireEvent.click(await screen.findByRole('button', { name: /Ana Cruz/ }))
    const step = await screen.findByRole('region', { name: 'Training assessment' })
    const save = within(step).getByRole('button', { name: 'Save assessment' })
    expect(save).toBeDisabled()
    for (const name of ['TrackTour orientation', 'Safety procedures', 'Navigation and GPS', 'Delivery procedures', 'Passenger procedures', 'Practical assessment']) {
      fireEvent.click(within(within(step).getByRole('radiogroup', { name })).getByRole('radio', { name: name === 'Passenger procedures' ? 'Failed' : 'Passed' }))
    }
    fireEvent.click(save)
    await waitFor(() =>
      expect(api.post).toHaveBeenCalledWith('/onboarding-office/applicants/9/assessment', expect.objectContaining({
        score: 80,
        items: { orientation: 'passed', safety: 'passed', navigation: 'passed', delivery: 'passed', passenger: 'failed', practical: 'passed' },
      })),
    )
  })

  it('approves only the services the assessment qualifies for; reject and return need a reason', async () => {
    const items = ['orientation', 'safety', 'navigation', 'delivery', 'passenger', 'practical'].map((key) => ({ key, label: key, result: key === 'passenger' ? 'failed' : 'passed' }))
    mockOffice(detail({
      application_status: 'for_final_approval',
      appointment: { id: 5, status: 'checked_in', walk_in: false, checked_in_at: '2026-11-19T01:05:00Z', slot: slot(12, '09:00 AM', 4) },
      stages: stages(5),
      evaluation: evaluation({
        interview: { result: 'passed', notes: null },
        assessment: { result: 'passed', score: 85, notes: null, items },
        eligible_services: ['food'],
      }),
    }))
    api.post.mockResolvedValue({})
    renderAt(<RiderOnboardingOffice />, '/municipal/onboarding')

    fireEvent.click(await screen.findByRole('button', { name: /Ana Cruz/ }))
    const panel = await screen.findByRole('region', { name: 'Final evaluation' })
    expect(within(panel).getByRole('checkbox', { name: /Approve Ride-Hailing/ })).toBeDisabled()
    expect(within(panel).getByRole('checkbox', { name: /Approve Food Delivery/ })).toBeChecked()
    expect(within(panel).getByRole('button', { name: 'Reject applicant' })).toBeDisabled()
    expect(within(panel).getByRole('button', { name: 'Return for further evaluation' })).toBeDisabled()

    fireEvent.click(within(panel).getByRole('button', { name: 'Approve rider' }))
    await waitFor(() =>
      expect(api.post).toHaveBeenCalledWith('/onboarding-office/applicants/9/decision', { decision: 'approve', services: ['food'], remarks: undefined }),
    )

    fireEvent.change(within(panel).getByPlaceholderText(/Remarks/), { target: { value: 'Repeat the passenger module.' } })
    fireEvent.click(within(panel).getByRole('button', { name: 'Return for further evaluation' }))
    await waitFor(() =>
      expect(api.post).toHaveBeenCalledWith('/onboarding-office/applicants/9/decision', { decision: 'return', remarks: 'Repeat the passenger module.' }),
    )
  })

  it('quick-approves a test rider for the presentation, with the services chosen', async () => {
    mockOffice({ ...detail(), quick_approve_enabled: true } as ReturnType<typeof detail>)
    api.post.mockResolvedValue({})
    renderAt(<RiderOnboardingOffice />, '/municipal/onboarding')

    fireEvent.click(await screen.findByRole('button', { name: /Ana Cruz/ }))
    const box = await screen.findByRole('region', { name: 'Quick approve' })
    fireEvent.click(within(box).getByRole('checkbox', { name: 'Ride-Hailing' }))
    fireEvent.click(within(box).getByRole('button', { name: /Approve rider now/ }))

    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/onboarding-office/applicants/9/quick-approve', { services: ['food'] }))
    expect(await screen.findByText('Rider approved. They can now go online.')).toBeInTheDocument()
  })

  it('hides quick approve when it is turned off', async () => {
    mockOffice(detail())
    renderAt(<RiderOnboardingOffice />, '/municipal/onboarding')

    fireEvent.click(await screen.findByRole('button', { name: /Ana Cruz/ }))
    await screen.findByRole('button', { name: 'Check in' })
    expect(screen.queryByRole('region', { name: 'Quick approve' })).toBeNull()
  })

  it('verifies requirements in phase 1, and has no walk-in registration', async () => {
    mockOffice({ ...detail({ application_status: 'requirements_review', appointment: null, stages: stages(1) }) } as ReturnType<typeof detail>)
    api.post.mockResolvedValue({})
    renderAt(<RiderOnboardingOffice />, '/municipal/onboarding')

    expect(screen.queryByRole('tab', { name: /Walk-in/ })).toBeNull()
    fireEvent.click(await screen.findByRole('button', { name: /Ana Cruz/ }))
    const step = await screen.findByRole('region', { name: 'Verify requirements (phase 1)' })
    const returnButton = within(step).getByRole('button', { name: 'Return for correction' })
    expect(returnButton).toBeDisabled()
    // No scheduling before verification.
    expect(screen.queryByRole('region', { name: 'Schedule and reject' })).toBeNull()

    fireEvent.click(within(step).getByRole('button', { name: 'Verify requirements' }))
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/onboarding-office/applicants/9/requirements/verify', {}))

    fireEvent.change(within(step).getByPlaceholderText(/What needs correction/), { target: { value: 'Blurry OR/CR.' } })
    fireEvent.click(returnButton)
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/onboarding-office/applicants/9/requirements/return', { remarks: 'Blurry OR/CR.' }))
  })
})

describe('rider onboarding — phase 1 for the applicant', () => {
  it('waits for requirements verification before any training is scheduled', async () => {
    api.get.mockResolvedValue(state({
      application_status: 'requirements_review', application_status_label: 'Requirements under review',
      application: { ...state().application, submitted: true, requested_services: ['food'] },
      requirements: { verified: false, verified_at: null, remarks: null },
    }))
    renderAt(<RiderOnboardingPage />)

    expect(await screen.findByText('Requirements under review', { selector: 'p' })).toBeInTheDocument()
    expect(screen.queryByText('Step 4 of 4')).toBeNull()
    expect(screen.getByRole('button', { name: 'Edit' })).toBeInTheDocument()
  })

  it('shows the office note and lets the applicant resubmit when requirements are returned', async () => {
    api.get.mockResolvedValue(state({
      application_status: 'requirements_returned',
      application: { ...state().application, submitted: true, requested_services: ['food'] },
      requirements: { verified: false, verified_at: null, remarks: 'The OR/CR photo is blurry.' },
    }))
    renderAt(<RiderOnboardingPage />)

    expect(await screen.findByText('Your requirements need correction')).toBeInTheDocument()
    expect(screen.getByText('The OR/CR photo is blurry.')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Update and resubmit' }))
    expect(await screen.findByText('Step 2 of 4')).toBeInTheDocument()
  })
})

function fillMotorized(over: Record<string, string> = {}) {
  const values: Record<string, string> = {
    Brand: 'Honda', Model: 'TMX 155', Color: 'Blue', 'Year of manufacture': '2021', 'Fuel type': 'gasoline',
    'Engine displacement (CC)': '125', 'Plate number': 'ABC 1234', 'Registration status': 'registered',
    'Registration expiry': '2027-05-31', "Driver's license number": 'N01-23-456789', 'License expiry': '2028-01-01', ...over,
  }
  for (const [label, value] of Object.entries(values)) {
    // Fields appear as earlier choices are made (e.g. CC after the fuel type, expiry after the status).
    const el = screen.queryByLabelText(new RegExp(`^${label.replace(/[()]/g, (c) => `\\${c}`)}`))
    if (el) fireEvent.change(el, { target: { value } })
  }
}

// ---------------------------------------------------------------------------
// Rider onboarding Phase A (2026-11-30): vehicle details, plates, eligibility, office review.
// ---------------------------------------------------------------------------

describe('rider onboarding — Phase A vehicle rules (mirror of the server)', () => {
  it('normalises plates, refuses only clearly invalid ones and labels known formats', () => {
    expect(plateKey(' 123 - aaa ')).toBe('123AAA')
    for (const bad of ['ABC@123', 'A1', 'ABC123456', 'ABCDEF', '   ']) expect(plateProblem(bad)).not.toBeNull()
    expect(plateProblem('AB 12345')).toBeNull() // unusual but plausible: accepted (flagged by the server)
    expect(plateFormat('123aaa')).toBe('mc_2020_series')
    expect(plateFormat('abc-1234')).toBe('letters3_digits4')
    expect(plateFormat('ABC 123')).toBe('letters3_digits3')
    expect(plateFormat('AB12345')).toBeNull()
    expect(mvFileProblem('1301-00000123456')).toBeNull()
    expect(mvFileProblem('ABC-1')).not.toBeNull()
    expect(needsEngineCc('motorcycle', 'gasoline')).toBe(true)
    expect(needsEngineCc('car', 'electric')).toBe(false)
    expect(needsEngineCc('bicycle', null)).toBe(false)
  })
})

const DOCS_MOTORIZED = ["Driver's license (front)", "Driver's license (back)", 'Official Receipt (OR)', 'Certificate of Registration (CR)', 'Vehicle photo']

describe('rider onboarding — Phase A form', () => {
  beforeEach(() => {
    api.get.mockReset()
    api.post.mockReset()
  })

  it('shows all five vehicles; a bicycle cannot ride-hail and needs only a photo', async () => {
    api.get.mockResolvedValue(state())
    api.post.mockResolvedValue(state())
    renderAt(<RiderOnboardingPage />)

    const group = await screen.findByRole('radiogroup', { name: 'Vehicle type' })
    expect(within(group).getAllByRole('radio').map((r) => r.textContent?.split(/Food|Ride/)[0])).toEqual(['Motorcycle', 'Tricycle', 'Car', 'Van', 'Bicycle'])
    fireEvent.click(screen.getByRole('checkbox', { name: /Ride-Hailing/ }))
    fireEvent.click(within(group).getByRole('radio', { name: /Bicycle/ }))
    const rideHailing = screen.getByRole('checkbox', { name: /Ride-Hailing/ })
    expect(rideHailing).toBeDisabled()
    expect(rideHailing).toHaveTextContent('Not available for a bicycle')
    expect(screen.queryByLabelText(/^Plate number/)).toBeNull()
    expect(screen.queryByLabelText(/^Engine displacement/)).toBeNull()
    expect(screen.queryByLabelText(/^Driver's license number/)).toBeNull()
    // No brand, model, color or serial number for a bicycle (product owner, 2026-11-30).
    for (const label of [/^Brand/, /^Model/, /^Color/, /^Frame/]) expect(screen.queryByLabelText(label)).toBeNull()
    expect(screen.getByText(/A bicycle needs only a photo of it/)).toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: /Continue/ }))

    // Documents: only the bicycle photo (required) and the optional clearance.
    expect(await screen.findByLabelText('Bicycle photo')).toBeInTheDocument()
    expect(screen.queryByLabelText("Driver's license (front)")).toBeNull()
    expect(screen.queryByLabelText('Official Receipt (OR)')).toBeNull()
    fireEvent.click(screen.getByRole('button', { name: /Submit application/ }))
    expect(await screen.findByText('Upload a photo of your bicycle.')).toBeInTheDocument()
    expect(api.post).not.toHaveBeenCalled()

    const photo = new File(['x'], 'bike.jpg', { type: 'image/jpeg' })
    fireEvent.change(screen.getByLabelText('Bicycle photo'), { target: { files: [photo] } })
    fireEvent.click(screen.getByRole('button', { name: /Submit application/ }))
    await waitFor(() => expect(api.post).toHaveBeenCalled())
    const form = api.post.mock.calls[0]![1] as FormData
    expect(form.getAll('requested_services[]')).toEqual(['food'])
    expect([form.get('vehicle_type'), form.get('vehicle_photo')]).toEqual(['bicycle', photo])
    expect([form.get('vehicle_make'), form.get('vehicle_model'), form.get('vehicle_color')]).toEqual([null, null, null])
    expect(form.get('vehicle_plate_number')).toBeNull()
    expect(form.get('license_number')).toBeNull()
  })

  it('asks for every motorized detail inline, shows how the plate is saved, and handles a registered vehicle awaiting its plate', async () => {
    api.get.mockResolvedValue(state())
    api.post.mockResolvedValue(state())
    renderAt(<RiderOnboardingPage />)

    await screen.findByRole('radiogroup', { name: 'Vehicle type' })
    fireEvent.click(screen.getByRole('button', { name: /Continue/ }))
    for (const msg of ['Choose the brand.', 'Enter the year of manufacture.', 'Choose the fuel type.', 'Enter the engine displacement (CC) from your OR/CR.',
      'Enter the plate number. If your registered vehicle is still waiting for its plate, tick the box below the plate.', 'Choose the registration status.', "Enter your driver's license number."]) {
      expect(await screen.findByText(msg)).toBeInTheDocument()
    }

    fireEvent.change(screen.getByLabelText(/^Plate number/), { target: { value: 'abc-1234' } })
    expect(screen.getByText('ABC1234')).toBeInTheDocument()
    expect(screen.getByText(/Recognised format/)).toBeInTheDocument()
    fireEvent.change(screen.getByLabelText(/^Plate number/), { target: { value: 'AB 12345' } })
    expect(screen.getByText(/Unusual format: the Tourism Office will check it/)).toBeInTheDocument()

    // A brand not on the list: choose Other and type it.
    fireEvent.change(screen.getByLabelText(/^Brand/), { target: { value: 'Lifan' } })
    fireEvent.click(screen.getByRole('button', { name: /Continue/ }))
    expect(await screen.findByText('Choose a brand from the list, or choose Other and type it.')).toBeInTheDocument()

    fillMotorized({ Brand: 'Other' })
    fireEvent.change(screen.getByLabelText(/^Brand name/), { target: { value: 'Lifan' } })
    // R2 (revised): a REGISTERED vehicle whose physical plate is not released yet.
    fireEvent.click(screen.getByLabelText(/^Registered, but the physical plate is not released yet/))
    expect(screen.queryByLabelText(/^Plate number/)).toBeNull()
    fireEvent.change(screen.getByLabelText(/^Temporary plate shows the/), { target: { value: 'conduction_sticker' } })
    fireEvent.change(screen.getByLabelText(/^Conduction sticker number/), { target: { value: 'd2 a123' } })
    fireEvent.click(screen.getByRole('button', { name: /Continue/ }))

    for (const label of [...DOCS_MOTORIZED, 'Temporary plate photo']) {
      fireEvent.change(await screen.findByLabelText(label), { target: { files: [new File(['x'], 'f.jpg', { type: 'image/jpeg' })] } })
    }
    fireEvent.click(screen.getByRole('button', { name: /Submit application/ }))
    await waitFor(() => expect(api.post).toHaveBeenCalled())
    const form = api.post.mock.calls[0]![1] as FormData
    expect([form.get('vehicle_make'), form.get('vehicle_make_other'), form.get('no_plate_yet'), form.get('vehicle_temporary_id_type'), form.get('vehicle_mv_file_number')])
      .toEqual(['Other', 'Lifan', '1', 'conduction_sticker', 'd2 a123'])
    expect(form.get('vehicle_plate_number')).toBeNull()
    expect(form.get('vehicle_registration_status')).toBe('registered')
    expect(form.get('temporary_plate_photo')).not.toBeNull()
  })

  it('lets a vehicle whose registration is in process apply without a plate, and says it cannot work until registered', async () => {
    api.get.mockResolvedValue(state())
    api.post.mockResolvedValue(state())
    renderAt(<RiderOnboardingPage />)
    await screen.findByRole('radiogroup', { name: 'Vehicle type' })
    fillMotorized({ 'Registration status': 'in_process', 'Plate number': '' })
    expect(screen.getByText(/You can apply now, but you cannot accept bookings or deliveries until the registration is complete/)).toBeInTheDocument()
    expect(screen.queryByLabelText(/^Registered, but the physical plate is not released yet/)).toBeNull()
    expect(screen.queryByLabelText(/^Registration expiry/)).toBeNull()
    fireEvent.click(screen.getByRole('button', { name: /Continue/ }))
    expect(await screen.findByLabelText('Official Receipt (OR)')).toBeInTheDocument()
  })

  it('shows the server refusing a duplicate plate on the plate field', async () => {
    api.get.mockResolvedValue(state())
    api.post.mockRejectedValue(Object.assign(new Error('422'), {
      isAxiosError: true,
      response: { status: 422, data: { errors: { vehicle_plate_number: ['This plate number is already registered to another TrackTour rider. If this is your vehicle, contact the Tourism Office to review it.'] } } },
    }))
    renderAt(<RiderOnboardingPage />)
    await screen.findByRole('radiogroup', { name: 'Vehicle type' })
    fillMotorized()
    fireEvent.click(screen.getByRole('button', { name: /Continue/ }))
    for (const label of DOCS_MOTORIZED) {
      fireEvent.change(await screen.findByLabelText(label), { target: { files: [new File(['x'], 'f.jpg', { type: 'image/jpeg' })] } })
    }
    fireEvent.click(screen.getByRole('button', { name: /Submit application/ }))
    // Back on the vehicle part, with the message under the plate.
    expect(await screen.findByText(/already registered to another TrackTour rider/)).toBeInTheDocument()
    expect(screen.getByLabelText(/^Plate number/)).toHaveAttribute('aria-invalid', 'true')
  })
})

describe('rider onboarding — registration policy for the applicant', () => {
  it('explains why the vehicle cannot be activated and sends the updated registration', async () => {
    api.get.mockReset()
    api.post.mockReset()
    api.get.mockResolvedValue(state({
      application: { ...state().application, submitted: true, requested_services: ['food'], vehicle_type: 'motorcycle', vehicle_plate_number: null },
      application_status: 'requirements_review',
      requirements: { verified: false, verified_at: null, remarks: null },
      activation_blocker: 'This vehicle cannot be activated until its registration is complete. Ask the rider to update the application with the new registration.',
    }))
    api.post.mockResolvedValue({})
    renderAt(<RiderOnboardingPage />)

    const card = await screen.findByRole('status', { name: 'Vehicle registration' })
    expect(card).toHaveTextContent('Please update the application with the new registration.')
    expect(card).toHaveTextContent("you can't accept bookings or deliveries")
    fireEvent.click(within(card).getByRole('button', { name: 'Update my registration' }))
    fireEvent.change(within(card).getByLabelText('Registration expiry'), { target: { value: '2027-11-30' } })
    fireEvent.click(within(card).getByRole('button', { name: 'Save registration' }))
    expect(await within(card).findByText('Enter the plate number, or the MV File / conduction sticker number of your temporary plate.')).toBeInTheDocument()
    fireEvent.change(within(card).getByLabelText('Plate number (if issued)'), { target: { value: '789 ccc' } })
    fireEvent.click(within(card).getByRole('button', { name: 'Save registration' }))
    await waitFor(() => expect(api.post).toHaveBeenCalled())
    const [url, body] = api.post.mock.calls[0]!
    expect(url).toBe('/rider/onboarding/registration')
    expect([(body as FormData).get('vehicle_registration_status'), (body as FormData).get('vehicle_registration_expiry'), (body as FormData).get('vehicle_plate_number')]).toEqual(['registered', '2027-11-30', '789 CCC'])
  })
})

describe('rider onboarding — browser check follow-ups', () => {
  it('drops a field message as soon as the field is filled', async () => {
    api.get.mockReset(); api.post.mockReset()
    api.get.mockResolvedValue(state())
    renderAt(<RiderOnboardingPage />)
    await screen.findByRole('radiogroup', { name: 'Vehicle type' })
    fireEvent.click(screen.getByRole('radio', { name: /Motorcycle/ }))
    fireEvent.click(screen.getByRole('button', { name: /Continue/ }))
    expect(await screen.findByText('Choose the brand.')).toBeInTheDocument()
    fireEvent.change(screen.getByLabelText(/^Brand/), { target: { value: 'Honda' } })
    expect(screen.queryByText('Choose the brand.')).toBeNull()
    expect(screen.getByText('Enter the model.')).toBeInTheDocument()
  })

  it('tells a rider waiting for the plate that the registration is in order', async () => {
    api.get.mockReset(); api.post.mockReset()
    api.get.mockResolvedValue(state({
      application: { ...state().application, submitted: true, requested_services: ['food'], vehicle_type: 'motorcycle', vehicle_plate_number: null, vehicle_mv_file_number: 'D2A123', vehicle_temporary_id_type: 'conduction_sticker', vehicle_registration_status: 'registered' },
      application_status: 'requirements_review',
      requirements: { verified: false, verified_at: null, remarks: null },
      activation_blocker: 'This vehicle is waiting for its physical plate. The Tourism Office must verify the OR/CR and the temporary plate before activation.',
    }))
    renderAt(<RiderOnboardingPage />)
    const card = await screen.findByRole('status', { name: 'Vehicle registration' })
    expect(card).toHaveTextContent('Your registration is in order.')
    expect(card).not.toHaveTextContent('until your vehicle has a valid registration')
    expect(within(card).getByRole('button', { name: 'Add my plate' })).toBeInTheDocument()
  })
})

describe('rider onboarding — Phase A office review', () => {
  it('shows the vehicle details and what to check, and allows a duplicate plate only with a reason', async () => {
    const base = detail({ application_status: 'requirements_review', appointment: null, stages: stages(1) })
    mockOffice({
      ...base,
      applicant: {
        ...base.applicant,
        vehicle: { ...base.applicant.vehicle, make: 'Lifan', make_unlisted: true, model: 'LF125', year: 2021, engine_cc: 125, color: 'Red', fuel_type: 'gasoline', plate_number: 'AB12345', plate_original: 'ab 12345', registration_status: 'expired', registration_expiry: '2026-01-31' },
        review_flags: [{ key: 'plate_format_unrecognized', label: 'Plate AB12345 does not match a listed format. Check it against the OR/CR.' }, { key: 'brand_unlisted', label: 'Brand typed under Other: Lifan.' }],
      },
    } as ReturnType<typeof detail>)
    api.post.mockResolvedValue({})
    renderAt(<RiderOnboardingOffice />, '/municipal/onboarding')
    fireEvent.click(await screen.findByRole('button', { name: /Ana Cruz/ }))

    const details = await screen.findByRole('region', { name: 'Application details' })
    expect(within(details).getByText('not on list')).toBeInTheDocument()
    expect(within(details).getByText('(typed: ab 12345)')).toBeInTheDocument()
    expect(within(details).getByText('125')).toBeInTheDocument()
    const flags = within(details).getByLabelText('Check before verifying')
    expect(flags).toHaveTextContent('does not match a listed format')
    expect(flags).toHaveTextContent('Brand typed under Other: Lifan.')

    fireEvent.click(within(details).getByText('Allow a plate already used by another rider'))
    const allow = within(details).getByRole('button', { name: 'Allow this plate' })
    fireEvent.change(within(details).getByLabelText('Plate number to allow'), { target: { value: 'ab12345' } })
    expect(allow).toBeDisabled() // a reason is required
    fireEvent.change(within(details).getByLabelText('Reason for allowing the plate'), { target: { value: 'Shared family motorcycle' } })
    fireEvent.click(allow)
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/onboarding-office/applicants/9/plate-override', { plate_number: 'AB12345', reason: 'Shared family motorcycle' }))
  })
})
