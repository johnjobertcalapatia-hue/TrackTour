import { useEffect, useMemo, useState, type FormEvent, type ReactNode } from 'react'
import axios from 'axios'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { AlertTriangle, ArrowLeft, ArrowRight, Bike, Car, Check, FileUp, ImageIcon, Info, Loader2, UtensilsCrossed } from 'lucide-react'
import { apiErrorMessage, post } from '@/shared/services/api'
import { cn } from '@/shared/utils'
import { rideVehicleIcon } from '@/features/tourist/components/ride/vehicleIcon'
import { SERVICE_LABELS, VEHICLE_LABELS, type OnboardingDocument, type RiderOnboardingState, type VehicleOptions } from '@/features/onboarding/types'
import { OTHER_BRAND, isMotorized, needsEngineCc, plateFormat, plateKey, plateProblem, temporaryIdProblem } from '@/features/onboarding/services/vehicle-rules'

const card = 'rounded-3xl bg-white p-6 shadow-[0_14px_34px_rgba(6,40,20,0.08)] ring-1 ring-[#E7E2D6] sm:p-8'
const input =
  'w-full rounded-2xl border border-[#E2E8E3] bg-white px-4 py-3 text-sm text-[#14351F] outline-none transition focus:border-[#2E8B57] focus:ring-4 focus:ring-[#2E8B57]/15'
const MAX_FILE_BYTES = 8 * 1024 * 1024
const DOC_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf']
const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/webp']

/** Used when an older server sends no options (the server still decides). */
const FALLBACK_OPTIONS: VehicleOptions = {
  vehicles: Object.entries(VEHICLE_LABELS).map(([key, label]) => ({
    key, label, motorized: key !== 'bicycle', services: key === 'bicycle' ? ['food'] : ['food', 'transport'],
    brand_group: key === 'bicycle' ? 'bicycle' : key === 'car' || key === 'van' ? 'four_wheel' : 'two_wheel',
  })),
  brands: { two_wheel: [], four_wheel: [], bicycle: [] },
  fuel_types: { gasoline: 'Gasoline', diesel: 'Diesel', electric: 'Electric', hybrid: 'Hybrid', lpg: 'LPG', other: 'Other' },
  registration_statuses: { registered: 'Registered (current)', expired: 'Registration expired', in_process: 'New vehicle, registration in process' },
  temporary_id_types: { mv_file: 'MV File Number', conduction_sticker: 'Conduction sticker number' },
  plate: { min: 4, max: 8, formats: {} },
  engine_cc: { min: 49, max: 9999 },
  year: { min: 1980, max: new Date().getFullYear() + 1 },
}

type Form = {
  vehicle_type: string
  vehicle_make: string
  vehicle_make_other: string
  vehicle_model: string
  vehicle_year: string
  vehicle_color: string
  vehicle_fuel_type: string
  vehicle_engine_cc: string
  vehicle_chassis_number: string
  vehicle_plate_number: string
  no_plate_yet: boolean
  vehicle_temporary_id_type: string
  vehicle_mv_file_number: string
  vehicle_registration_status: string
  vehicle_registration_expiry: string
  license_number: string
  license_expiry: string
}

const VEHICLE_FIELDS = new Set<string>([
  'requested_services', 'vehicle_type', 'vehicle_make', 'vehicle_make_other', 'vehicle_model', 'vehicle_year', 'vehicle_color', 'vehicle_fuel_type',
  'vehicle_engine_cc', 'vehicle_chassis_number', 'vehicle_plate_number', 'vehicle_temporary_id_type', 'vehicle_mv_file_number',
  'vehicle_registration_status', 'vehicle_registration_expiry', 'license_number', 'license_expiry',
])

/**
 * Rider onboarding Phase A (/rider/onboarding, step 2–3): service and vehicle,
 * then documents. Fields follow the chosen vehicle: a bicycle (food delivery
 * only) needs only a photo — no brand, model, color, plate, engine CC,
 * driver's license, OR or CR (product owner, 2026-11-30). A motorized vehicle
 * is activated only with a valid registration; one still waiting for its
 * physical plate gives its MV File / conduction sticker number and a photo of
 * the temporary plate. The server applies the same rules.
 */
export default function RiderVehicleApplication({ data, onDone, onCancel }: { data: RiderOnboardingState; onDone: () => void; onCancel?: () => void }) {
  const queryClient = useQueryClient()
  const app = data.application
  const options = data.vehicle_options ?? FALLBACK_OPTIONS
  const [part, setPart] = useState<'vehicle' | 'documents'>('vehicle')
  const [services, setServices] = useState<string[]>(app.requested_services.length ? app.requested_services : ['food'])
  const [form, setForm] = useState<Form>({
    vehicle_type: app.vehicle_type ?? 'motorcycle',
    vehicle_make: app.vehicle_make_unlisted ? OTHER_BRAND : app.vehicle_make ?? '',
    vehicle_make_other: app.vehicle_make_unlisted ? app.vehicle_make ?? '' : '',
    vehicle_model: app.vehicle_model ?? '',
    vehicle_year: app.vehicle_year ? String(app.vehicle_year) : '',
    vehicle_color: app.vehicle_color ?? '',
    vehicle_fuel_type: app.vehicle_fuel_type ?? '',
    vehicle_engine_cc: app.vehicle_engine_cc ? String(app.vehicle_engine_cc) : '',
    vehicle_chassis_number: app.vehicle_chassis_number ?? '',
    vehicle_plate_number: app.vehicle_plate_number ?? '',
    no_plate_yet: Boolean(app.vehicle_mv_file_number),
    vehicle_temporary_id_type: app.vehicle_temporary_id_type ?? 'mv_file',
    vehicle_mv_file_number: app.vehicle_mv_file_number ?? '',
    vehicle_registration_status: app.vehicle_registration_status ?? '',
    vehicle_registration_expiry: app.vehicle_registration_expiry ?? '',
    license_number: app.license_number ?? '',
    license_expiry: app.license_expiry ?? '',
  })
  const [files, setFiles] = useState<Record<string, File | null>>({})
  const [errors, setErrors] = useState<Record<string, string[]>>({})

  const vehicle = options.vehicles.find((v) => v.key === form.vehicle_type) ?? options.vehicles[0]!
  const motorized = isMotorized(form.vehicle_type)
  const bicycle = form.vehicle_type === 'bicycle'
  const brands = options.brands[vehicle.brand_group] ?? []
  const set = <K extends keyof Form>(key: K, value: Form[K]) => {
    setForm((f) => ({ ...f, [key]: value }))
    // A fixed field drops its message at once (seen on mobile: errors stayed under filled fields).
    setErrors((e) => (e[key as string] ? Object.fromEntries(Object.entries(e).filter(([k]) => k !== key)) : e))
  }
  const inProcess = form.vehicle_registration_status === 'in_process'
  // R2 (revised): registered, physical plate not released yet (never for a registration in process).
  const awaitingPlate = motorized && form.no_plate_yet && !inProcess

  const chooseVehicle = (key: string) => {
    const next = options.vehicles.find((v) => v.key === key)
    setForm((f) => ({
      ...f,
      vehicle_type: key,
      // Brands differ by vehicle group: a brand from another group is cleared.
      vehicle_make: next && next.brand_group !== vehicle.brand_group && f.vehicle_make !== OTHER_BRAND ? '' : f.vehicle_make,
    }))
    // A bicycle cannot carry passengers: drop ride-hailing if it was chosen.
    if (next && !next.services.includes('transport')) setServices((cur) => cur.filter((s) => s !== 'transport'))
  }
  const toggleService = (s: string) => {
    if (!vehicle.services.includes(s)) return
    setServices((cur) => (cur.includes(s) ? cur.filter((x) => x !== s) : [...cur, s]))
  }

  /** The same checks the server makes, for instant feedback (the server still decides). */
  const vehicleErrors = (): Record<string, string[]> => {
    const e: Record<string, string> = {}
    const blank = (k: keyof Form) => !String(form[k]).trim()
    if (services.length === 0) e.requested_services = 'Choose at least one rider service.'
    if (motorized) {
      if (blank('vehicle_make')) e.vehicle_make = 'Choose the brand.'
      else if (form.vehicle_make !== OTHER_BRAND && !brands.includes(form.vehicle_make)) e.vehicle_make = 'Choose a brand from the list, or choose Other and type it.'
      if (form.vehicle_make === OTHER_BRAND && blank('vehicle_make_other')) e.vehicle_make_other = 'Type the brand.'
      if (blank('vehicle_model')) e.vehicle_model = 'Enter the model.'
      if (blank('vehicle_color')) e.vehicle_color = 'Enter the color.'
      const year = Number(form.vehicle_year)
      if (blank('vehicle_year')) e.vehicle_year = 'Enter the year of manufacture.'
      else if (year < options.year.min || year > options.year.max) e.vehicle_year = `Enter a year from ${options.year.min} to ${options.year.max}.`
      if (blank('vehicle_fuel_type')) e.vehicle_fuel_type = 'Choose the fuel type.'
      if (needsEngineCc(form.vehicle_type, form.vehicle_fuel_type)) {
        const cc = Number(form.vehicle_engine_cc)
        if (blank('vehicle_engine_cc')) e.vehicle_engine_cc = 'Enter the engine displacement (CC) from your OR/CR.'
        else if (cc < options.engine_cc.min || cc > options.engine_cc.max) e.vehicle_engine_cc = `Enter the engine displacement in CC (${options.engine_cc.min} to ${options.engine_cc.max}).`
      }
      if (awaitingPlate) {
        const p = temporaryIdProblem(form.vehicle_temporary_id_type, form.vehicle_mv_file_number)
        if (p) e.vehicle_mv_file_number = p
        if (form.vehicle_registration_status && form.vehicle_registration_status !== 'registered') {
          e.vehicle_registration_status = 'A vehicle waiting for its physical plate must already be registered. If the registration is not complete, choose "Registration in process".'
        }
      } else if (!inProcess || !blank('vehicle_plate_number')) {
        // A registration still in process may apply without a plate.
        const p = plateProblem(form.vehicle_plate_number)
        if (p) e.vehicle_plate_number = blank('vehicle_plate_number') ? 'Enter the plate number. If your registered vehicle is still waiting for its plate, tick the box below the plate.' : p
      }
      if (blank('vehicle_registration_status')) e.vehicle_registration_status ??= 'Choose the registration status.'
      else if (form.vehicle_registration_status !== 'in_process' && blank('vehicle_registration_expiry')) e.vehicle_registration_expiry = 'Enter the registration expiry date from your OR.'
      if (blank('license_number')) e.license_number = "Enter your driver's license number."
      if (blank('license_expiry')) e.license_expiry = "Enter your driver's license expiry date."
      else if (form.license_expiry <= new Date().toISOString().slice(0, 10)) e.license_expiry = "Your driver's license must not be expired."
    }
    return Object.fromEntries(Object.entries(e).map(([k, v]) => [k, [v]]))
  }

  // Documents for this vehicle (R4/R5): the server's list, with requirements following the vehicle chosen here.
  const earlierForm = app.submitted && !app.form_version
  const hasCombinedOrCr = app.documents.some((d) => d.key === 'or_cr_image' && d.uploaded)
  const docs = useMemo(() => {
    const required = (key: OnboardingDocument['key']) => {
      if (key === 'vehicle_photo') return !earlierForm
      if (!motorized) return false
      if (key === 'drivers_license_front' || key === 'drivers_license_back') return true
      if (key === 'or_image' || key === 'cr_image') return !hasCombinedOrCr
      if (key === 'temporary_plate_photo') return awaitingPlate
      return false
    }
    return app.documents
      .filter((d) => motorized || d.key === 'vehicle_photo' || d.key === 'nbi_clearance')
      .filter((d) => d.key !== 'temporary_plate_photo' || awaitingPlate)
      .map((d) => ({ ...d, required: required(d.key), name: d.key === 'vehicle_photo' && bicycle ? 'Bicycle photo' : d.name }))
  }, [app.documents, motorized, bicycle, earlierForm, hasCombinedOrCr, awaitingPlate])

  const documentErrors = (): Record<string, string[]> => {
    const e: Record<string, string[]> = {}
    for (const d of docs) {
      const f = files[d.key]
      if (d.required && !f && !d.uploaded) {
        e[d.key] = [d.key === 'vehicle_photo' ? `Upload a photo of your ${bicycle ? 'bicycle' : 'vehicle'}.` : d.key === 'temporary_plate_photo' ? 'Upload a photo of your temporary plate.' : `Upload your ${d.name}.`]
      }
      if (f && f.size > MAX_FILE_BYTES) e[d.key] = ['This file is larger than 8 MB.']
      const photoOnly = d.key === 'vehicle_photo' || d.key === 'temporary_plate_photo'
      if (f && !(photoOnly ? PHOTO_TYPES : DOC_TYPES).includes(f.type)) e[d.key] = [photoOnly ? 'Use a JPG, PNG or WebP photo.' : 'Use a JPG, PNG, WebP or PDF file.']
    }
    return e
  }

  const submit = useMutation({
    mutationFn: () => {
      const body = new FormData()
      services.forEach((s) => body.append('requested_services[]', s))
      const fields: (keyof Form)[] = ['vehicle_type']
      if (motorized) {
        fields.push('vehicle_make', 'vehicle_model', 'vehicle_color', 'vehicle_year', 'vehicle_fuel_type', 'vehicle_chassis_number', 'vehicle_registration_status', 'license_number', 'license_expiry')
        if (form.vehicle_make === OTHER_BRAND) fields.push('vehicle_make_other')
        if (needsEngineCc(form.vehicle_type, form.vehicle_fuel_type)) fields.push('vehicle_engine_cc')
        if (!inProcess) fields.push('vehicle_registration_expiry')
        if (awaitingPlate) {
          fields.push('vehicle_temporary_id_type', 'vehicle_mv_file_number')
          body.append('no_plate_yet', '1')
        } else {
          fields.push('vehicle_plate_number')
        }
      }
      fields.forEach((k) => {
        const v = String(form[k]).trim()
        if (v) body.append(k, v)
      })
      docs.forEach((d) => {
        const f = files[d.key]
        if (f) body.append(d.key, f)
      })
      return post('/rider/onboarding/application', body)
    },
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['rider-onboarding'] })
      onDone()
    },
    onError: (e) => {
      if (axios.isAxiosError(e) && e.response?.status === 422) {
        const errs = (e.response.data as { errors?: Record<string, string[]> }).errors ?? {}
        setErrors(errs)
        if (Object.keys(errs).some((k) => VEHICLE_FIELDS.has(k.split('.')[0]!))) setPart('vehicle')
      }
    },
  })

  const goNext = (e: FormEvent) => {
    e.preventDefault()
    const found = vehicleErrors()
    setErrors(found)
    if (Object.keys(found).length === 0) setPart('documents')
  }

  const err = (key: string) => errors[key]?.[0]
  const text = (key: keyof Form, label: string, props: React.InputHTMLAttributes<HTMLInputElement> & { required?: boolean; hint?: string } = {}) => {
    const { required, hint, ...rest } = props
    return (
      <Field id={`app-${key}`} label={label} required={required} hint={hint} error={err(key)}>
        <input id={`app-${key}`} value={String(form[key])} onChange={(e) => set(key, e.target.value as never)} className={input} aria-invalid={!!err(key)} {...rest} />
      </Field>
    )
  }

  const plateFmt = form.vehicle_plate_number.trim() && !plateProblem(form.vehicle_plate_number) ? plateFormat(form.vehicle_plate_number) : null

  return (
    <div className={card}>
      <div className="mb-6 flex gap-2" aria-label="Application parts">
        {(['vehicle', 'documents'] as const).map((p, i) => (
          <span key={p} className={cn('h-1.5 flex-1 rounded-full', part === p || (p === 'vehicle' && part === 'documents') ? 'bg-[#2E8B57]' : 'bg-[#E2E8E3]')} aria-label={i === 0 ? 'Vehicle and service' : 'Documents'} />
        ))}
      </div>

      {part === 'vehicle' ? (
        <form onSubmit={goNext} noValidate className="space-y-8">
          <fieldset>
            <legend className="text-lg font-bold">Your vehicle</legend>
            <p className="text-sm text-[#5B6A60]">Choose the vehicle you will use. The services below follow your choice.</p>
            <div className="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5" role="radiogroup" aria-label="Vehicle type">
              {options.vehicles.map((v) => {
                const on = v.key === form.vehicle_type
                const Icon = v.key === 'bicycle' ? Bike : rideVehicleIcon(v.key)
                return (
                  <button
                    key={v.key}
                    type="button"
                    role="radio"
                    aria-checked={on}
                    onClick={() => chooseVehicle(v.key)}
                    className={cn('flex flex-col items-center gap-2 rounded-2xl p-4 text-center ring-2 transition', on ? 'bg-[#E6F2EB] ring-[#2E8B57]' : 'bg-white ring-[#E2E8E3] hover:ring-[#CFE5D7]')}
                  >
                    <span className={cn('flex h-11 w-11 items-center justify-center rounded-xl', on ? 'bg-[#0B5D2E] text-[#FFD000]' : 'bg-[#F4F6F4] text-[#0B5D2E]')}>
                      <Icon className="h-6 w-6" aria-hidden="true" />
                    </span>
                    <span className="text-sm font-bold">{v.label}</span>
                    <span className="text-[11px] leading-tight text-[#5B6A60]">{v.services.map((s) => SERVICE_LABELS[s] ?? s).join(' · ')}</span>
                  </button>
                )
              })}
            </div>
          </fieldset>

          <fieldset>
            <legend className="text-lg font-bold">Rider service</legend>
            <p className="text-sm text-[#5B6A60]">Select one or both, subject to your vehicle.</p>
            <div className="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
              {[
                { key: 'food', icon: UtensilsCrossed, text: 'Pick up from restaurants and deliver to tourists.' },
                { key: 'transport', icon: Car, text: 'Drive passengers around Bansud and nearby towns.' },
              ].map((s) => {
                const on = services.includes(s.key)
                const blocked = !vehicle.services.includes(s.key)
                return (
                  <button
                    key={s.key}
                    type="button"
                    role="checkbox"
                    aria-checked={on}
                    aria-disabled={blocked}
                    disabled={blocked}
                    onClick={() => toggleService(s.key)}
                    className={cn('flex items-start gap-3 rounded-2xl p-4 text-left ring-2 transition disabled:cursor-not-allowed disabled:opacity-60', on ? 'bg-[#E6F2EB] ring-[#2E8B57]' : 'bg-white ring-[#E2E8E3] hover:ring-[#CFE5D7]')}
                  >
                    <span className={cn('flex h-10 w-10 shrink-0 items-center justify-center rounded-xl', on ? 'bg-[#0B5D2E] text-[#FFD000]' : 'bg-[#F4F6F4] text-[#0B5D2E]')}>
                      <s.icon className="h-5 w-5" aria-hidden="true" />
                    </span>
                    <span className="min-w-0 flex-1">
                      <span className="block font-bold">{SERVICE_LABELS[s.key]}</span>
                      <span className="block text-sm text-[#5B6A60]">{blocked ? 'Not available for a bicycle: ride-hailing needs a motorcycle, tricycle, car or van to carry passengers safely.' : s.text}</span>
                    </span>
                    {on && <Check className="h-5 w-5 shrink-0 text-[#0B5D2E]" aria-hidden="true" />}
                  </button>
                )
              })}
            </div>
            {err('requested_services') && <p className="mt-2 text-xs text-red-600">{err('requested_services')}</p>}
          </fieldset>

          {motorized && (
            <Section title="Vehicle details">
              <Field id="app-vehicle_make" label="Brand" required error={err('vehicle_make')} hint="Start typing to search, or choose Other.">
                <input
                  id="app-vehicle_make"
                  list="vehicle-brands"
                  value={form.vehicle_make}
                  onChange={(e) => set('vehicle_make', e.target.value)}
                  className={input}
                  autoComplete="off"
                  placeholder={vehicle.brand_group === 'four_wheel' ? 'Toyota' : 'Honda'}
                  aria-invalid={!!err('vehicle_make')}
                />
                <datalist id="vehicle-brands">
                  {[...brands, OTHER_BRAND].map((b) => <option key={b} value={b} />)}
                </datalist>
              </Field>
              {form.vehicle_make === OTHER_BRAND && text('vehicle_make_other', 'Brand name', { required: true, maxLength: 50, hint: 'The Tourism Office checks brands not on the list.' })}
              {text('vehicle_model', 'Model', { required: true, maxLength: 50, placeholder: vehicle.brand_group === 'four_wheel' ? 'Vios' : 'Click 125' })}
              {text('vehicle_color', 'Color', { required: true, maxLength: 30, placeholder: 'Red' })}
              {text('vehicle_year', 'Year of manufacture', { required: true, type: 'number', inputMode: 'numeric', min: options.year.min, max: options.year.max })}
              <Field id="app-vehicle_fuel_type" label="Fuel type" required error={err('vehicle_fuel_type')}>
                <select id="app-vehicle_fuel_type" value={form.vehicle_fuel_type} onChange={(e) => set('vehicle_fuel_type', e.target.value)} className={input}>
                  <option value="">Choose…</option>
                  {Object.entries(options.fuel_types).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
                </select>
              </Field>
              {needsEngineCc(form.vehicle_type, form.vehicle_fuel_type) &&
                text('vehicle_engine_cc', 'Engine displacement (CC)', { required: true, type: 'number', inputMode: 'numeric', min: options.engine_cc.min, max: options.engine_cc.max, placeholder: '125', hint: 'As written on your OR/CR. Not guessed from the model name.' })}
              {text('vehicle_chassis_number', 'Chassis number', { maxLength: 30, hint: 'Optional. As written on your CR.' })}
            </Section>
          )}

          {motorized && (
            <Section title="Registration and plate">
              <Field id="app-vehicle_registration_status" label="Registration status" required error={err('vehicle_registration_status')}>
                <select id="app-vehicle_registration_status" value={form.vehicle_registration_status} onChange={(e) => set('vehicle_registration_status', e.target.value)} className={input}>
                  <option value="">Choose…</option>
                  {Object.entries(options.registration_statuses).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
                </select>
              </Field>
              {form.vehicle_registration_status && !inProcess &&
                text('vehicle_registration_expiry', 'Registration expiry', { required: true, type: 'date', hint: 'From your OR.' })}
              {(inProcess || form.vehicle_registration_status === 'expired') && (
                <p className="flex items-start gap-2 rounded-xl bg-[#FFF8E1] px-3 py-2 text-xs text-[#7A5B00] sm:col-span-2">
                  <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                  {inProcess
                    ? 'You can apply now, but you cannot accept bookings or deliveries until the registration is complete. Update it from your application page when it is.'
                    : 'You cannot accept bookings or deliveries with an expired registration. Renew it, then update your application.'}
                </p>
              )}
              {awaitingPlate ? (
                <>
                  <Field id="app-vehicle_temporary_id_type" label="Temporary plate shows the" required error={err('vehicle_temporary_id_type')}>
                    <select id="app-vehicle_temporary_id_type" value={form.vehicle_temporary_id_type} onChange={(e) => set('vehicle_temporary_id_type', e.target.value)} className={input}>
                      {Object.entries(options.temporary_id_types ?? FALLBACK_OPTIONS.temporary_id_types!).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
                    </select>
                  </Field>
                  {text('vehicle_mv_file_number', form.vehicle_temporary_id_type === 'conduction_sticker' ? 'Conduction sticker number' : 'MV File Number', {
                    required: true, maxLength: 30, hint: 'Not a plate number. The Tourism Office checks it with your OR/CR and the photo of the temporary plate before activation.',
                  })}
                </>
              ) : (
                <Field id="app-vehicle_plate_number" label="Plate number" required={!inProcess} error={err('vehicle_plate_number')}>
                  <input
                    id="app-vehicle_plate_number"
                    value={form.vehicle_plate_number}
                    onChange={(e) => set('vehicle_plate_number', e.target.value.toUpperCase())}
                    className={cn(input, 'font-mono uppercase tracking-wider')}
                    maxLength={30}
                    autoCapitalize="characters"
                    placeholder="ABC1234"
                    aria-invalid={!!err('vehicle_plate_number')}
                    aria-describedby="plate-note"
                  />
                  <p id="plate-note" className="mt-1 text-xs text-[#5B6A60]">
                    {form.vehicle_plate_number.trim() && !plateProblem(form.vehicle_plate_number) ? (
                      <>Saved as <b className="font-mono">{plateKey(form.vehicle_plate_number)}</b>. {plateFmt ? 'Recognised format.' : 'Unusual format: the Tourism Office will check it against your OR/CR.'}</>
                    ) : 'Copy it exactly as on your plate. Spaces and dashes are ignored.'}
                  </p>
                </Field>
              )}
              {!inProcess && (
                <div className="sm:col-span-2">
                  <label className="inline-flex items-start gap-2 text-sm font-semibold">
                    <input type="checkbox" checked={form.no_plate_yet} onChange={(e) => set('no_plate_yet', e.target.checked)} className="mt-0.5 h-4 w-4 accent-[#0B5D2E]" />
                    <span>Registered, but the physical plate is not released yet <span className="block text-xs font-normal text-[#5B6A60]">You will upload a photo of your temporary plate.</span></span>
                  </label>
                </div>
              )}
            </Section>
          )}

          {motorized && (
            <Section title="Driver's license">
              {text('license_number', "Driver's license number", { required: true, maxLength: 30, placeholder: 'N01-23-456789' })}
              {text('license_expiry', 'License expiry', { required: true, type: 'date' })}
            </Section>
          )}
          {bicycle && (
            <p className="flex items-start gap-2 rounded-2xl bg-[#F4F6F4] px-4 py-3 text-sm text-[#3F4B43]"><Info className="mt-0.5 h-4 w-4 shrink-0 text-[#0B5D2E]" aria-hidden="true" /> A bicycle needs only a photo of it. No brand, model, plate, engine CC, driver&apos;s license, OR or CR.</p>
          )}

          <p className="text-xs text-[#5B6A60]"><span className="text-red-600">*</span> Required</p>
          <div className="flex flex-wrap justify-end gap-3">
            {onCancel && <button type="button" onClick={onCancel} className="rounded-full px-5 py-3 text-sm font-semibold ring-1 ring-[#E2E8E3] hover:bg-[#F4F6F4]">Cancel</button>}
            <button type="submit" className="inline-flex items-center gap-2 rounded-full bg-[#0B5D2E] px-6 py-3 text-sm font-bold text-white hover:bg-[#094A25]">
              Continue <ArrowRight className="h-4 w-4" />
            </button>
          </div>
        </form>
      ) : (
        <form
          noValidate
          onSubmit={(e) => {
            e.preventDefault()
            const found = documentErrors()
            setErrors(found)
            if (Object.keys(found).length === 0) submit.mutate()
          }}
          className="space-y-6"
        >
          <div>
            <h2 className="text-lg font-bold">Upload your requirements</h2>
            <p className="text-sm text-[#5B6A60]">Clear photos or PDFs, up to 8 MB each. Bring the originals to your appointment.</p>
          </div>
          <ul className="grid grid-cols-1 gap-3 sm:grid-cols-2">
            {docs.map((doc) => (
              <li key={doc.key}>
                <DocumentPicker doc={doc} file={files[doc.key] ?? null} error={err(doc.key)} onPick={(f) => setFiles((cur) => ({ ...cur, [doc.key]: f }))} />
              </li>
            ))}
          </ul>
          {submit.isError && Object.keys(errors).length === 0 && <p className="text-sm text-red-600">{apiErrorMessage(submit.error)}</p>}
          <div className="flex flex-wrap justify-between gap-3">
            <button type="button" onClick={() => setPart('vehicle')} className="inline-flex items-center gap-2 rounded-full px-5 py-3 text-sm font-semibold ring-1 ring-[#E2E8E3] hover:bg-[#F4F6F4]">
              <ArrowLeft className="h-4 w-4" /> Back
            </button>
            <button type="submit" disabled={submit.isPending} className="inline-flex items-center gap-2 rounded-full bg-[#0B5D2E] px-6 py-3 text-sm font-bold text-white hover:bg-[#094A25] disabled:opacity-50">
              {submit.isPending && <Loader2 className="h-4 w-4 animate-spin" />} Submit application
            </button>
          </div>
        </form>
      )}
    </div>
  )
}

function Section({ title, children }: { title: string; children: ReactNode }) {
  return (
    <fieldset>
      <legend className="text-lg font-bold">{title}</legend>
      <div className="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2">{children}</div>
    </fieldset>
  )
}

function Field({ id, label, required, hint, error, children }: { id: string; label: string; required?: boolean; hint?: string; error?: string; children: ReactNode }) {
  return (
    <div>
      <label htmlFor={id} className="mb-1.5 block text-sm font-semibold">
        {label} {required ? <span className="text-red-600" aria-hidden="true">*</span> : <span className="font-normal text-[#7A867F]">(optional)</span>}
      </label>
      {children}
      {hint && !error && <p className="mt-1 text-xs text-[#5B6A60]">{hint}</p>}
      {error && <p className="mt-1 text-xs text-red-600" role="alert">{error}</p>}
    </div>
  )
}

/** One document: choose a file; a photo shows a preview and its size before sending. */
function DocumentPicker({ doc, file, error, onPick }: { doc: OnboardingDocument; file: File | null; error?: string; onPick: (f: File | null) => void }) {
  const photo = doc.key === 'vehicle_photo' || doc.key === 'temporary_plate_photo'
  const done = Boolean(file) || doc.uploaded
  const [preview, setPreview] = useState<string | null>(null)
  const [dims, setDims] = useState<{ w: number; h: number } | null>(null)
  useEffect(() => {
    // No preview where object URLs are unavailable (older browsers, tests); the upload still works.
    if (!file || !file.type.startsWith('image/') || typeof URL.createObjectURL !== 'function') {
      setPreview(null)
      setDims(null)
      return
    }
    let url: string
    try {
      url = URL.createObjectURL(file)
    } catch {
      return
    }
    setPreview(url)
    return () => URL.revokeObjectURL(url)
  }, [file])
  const small = dims && Math.min(dims.w, dims.h) < 480

  return (
    <div>
      <label className={cn('flex cursor-pointer items-center gap-3 rounded-2xl p-4 ring-2 transition', error ? 'bg-red-50 ring-red-300' : done ? 'bg-[#E6F2EB] ring-[#2E8B57]' : 'bg-white ring-[#E2E8E3] hover:ring-[#CFE5D7]')}>
        <span className={cn('flex h-12 w-12 shrink-0 items-center justify-center overflow-hidden rounded-xl', done ? 'bg-[#0B5D2E] text-white' : 'bg-[#F4F6F4] text-[#0B5D2E]')}>
          {preview ? (
            <img src={preview} alt="" className="h-full w-full object-cover" onLoad={(e) => setDims({ w: e.currentTarget.naturalWidth, h: e.currentTarget.naturalHeight })} />
          ) : done ? <Check className="h-5 w-5" /> : photo ? <ImageIcon className="h-5 w-5" /> : <FileUp className="h-5 w-5" />}
        </span>
        <span className="min-w-0 flex-1">
          <span className="block text-sm font-bold">
            {doc.name} {doc.required ? <span className="text-red-600">*</span> : <span className="font-normal text-[#7A867F]">(optional)</span>}
          </span>
          <span className="block truncate text-xs text-[#5B6A60]">
            {file ? `${file.name} · ${(file.size / 1024 / 1024).toFixed(1)} MB` : doc.uploaded ? 'Uploaded — choose a file to replace' : photo ? 'Choose a clear photo (JPG, PNG or WebP)' : 'Choose a file'}
          </span>
        </span>
        <input
          type="file"
          accept={photo ? 'image/jpeg,image/png,image/webp' : 'image/jpeg,image/png,image/webp,application/pdf'}
          className="sr-only"
          aria-label={doc.name}
          onChange={(e) => onPick(e.target.files?.[0] ?? null)}
        />
      </label>
      {small && !error && <p className="mt-1 text-xs text-[#7A5B00]">This photo is small ({dims!.w}×{dims!.h}). A larger, clear photo is easier to check.</p>}
      {error && <p className="mt-1 text-xs text-red-600" role="alert">{error}</p>}
    </div>
  )
}
