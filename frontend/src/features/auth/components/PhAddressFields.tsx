import { useEffect, useMemo, type ReactNode } from 'react'
import type { UseFormReturn } from 'react-hook-form'
import { MapPin } from 'lucide-react'
import { REQUIRED_LABEL } from '@/features/auth/services/registration-rules'
import {
  COUNTRY, formatPhAddress, municipalitiesIn, provincesOf, type AddressMunicipality,
} from '@/features/auth/services/ph-address'

interface Props {
  // The sign-up page's form; field names are fixed: province, municipality_id,
  // the barangay field, house_number, street, zip_code.
  form: UseFormReturn<any>
  municipalities: AddressMunicipality[]
  /** 'barangay' holds the barangay's name (business owner), 'barangay_id' its id (rider). */
  barangayField: 'barangay' | 'barangay_id'
  /** Prefix for element ids, so two forms never clash. */
  idPrefix: string
  /** An id of a hint describing the municipality choice (rider). */
  municipalityHintId?: string
}

const REQUIRED = new Set(['province', 'municipality_id', 'barangay', 'barangay_id', 'street'])

/**
 * The shared Philippine address form of the business owner and rider sign-ups:
 * Country (Philippines), Province, Municipality and Barangay from the
 * database, each list filtered by the one before; House No. (optional);
 * Street/Sitio/Purok; ZIP code (typed: no verified ZIP list yet).
 *
 * Changing the province clears the municipality, barangay and ZIP; changing
 * the municipality clears the barangay and ZIP. Nothing is ever written into
 * the street field: the full address is shown below, built from the parts.
 */
export default function PhAddressFields({ form, municipalities, barangayField, idPrefix, municipalityHintId }: Props) {
  const { register, watch, setValue, getValues, formState: { errors } } = form
  const id = (name: string) => `${idPrefix}-${name}`

  const provinces = useMemo(() => provincesOf(municipalities), [municipalities])
  const province = String(watch('province') ?? '')
  const municipalityId = Number(watch('municipality_id')) || 0
  const towns = useMemo(() => municipalitiesIn(municipalities, province), [municipalities, province])
  const town = towns.find((m) => m.id === municipalityId)
  const barangays = town?.barangays ?? []
  const barangayValue = String(watch(barangayField) ?? '')
  const barangayName = barangayField === 'barangay'
    ? barangayValue
    : barangays.find((b) => b.id === Number(barangayValue))?.name ?? ''

  // Fill the province when it is known but empty: from a restored municipality,
  // or when the database has a single province.
  useEffect(() => {
    if (getValues('province') || !provinces.length) return
    const restored = municipalities.find((m) => m.id === (Number(getValues('municipality_id')) || 0))
    const fill = restored?.province ?? (provinces.length === 1 ? provinces[0] : '')
    if (fill) setValue('province', fill)
  }, [provinces, municipalities, getValues, setValue])

  // A restored value (draft, or back from the code page) can arrive before its
  // options exist, and a <select> drops a value it has no option for. Put the
  // municipality and barangay back once their lists are shown.
  useEffect(() => {
    const current = String(getValues('municipality_id') ?? '')
    if (current && towns.some((m) => String(m.id) === current)) setValue('municipality_id', current)
  }, [towns, getValues, setValue])
  useEffect(() => {
    const current = String(getValues(barangayField) ?? '')
    const known = barangays.some((b) => (barangayField === 'barangay' ? b.name : String(b.id)) === current)
    if (current && known) setValue(barangayField, current)
  }, [barangays, barangayField, getValues, setValue])

  const quiet = { shouldDirty: true, shouldValidate: false } as const
  const clear = (...names: string[]) => names.forEach((name) => setValue(name, '', quiet))

  const err = (name: string) => (errors as Record<string, { message?: string } | undefined>)[name]?.message
  const errorOf = (name: string) => (err(name) ? <p id={`${id(name)}-error`} className="mt-1.5 text-xs text-red-600">{err(name)}</p> : null)
  const a11y = (name: string, hint?: string) => ({
    'aria-required': REQUIRED.has(name) || undefined,
    'aria-invalid': Boolean(err(name)),
    'aria-describedby': [err(name) ? `${id(name)}-error` : null, hint].filter(Boolean).join(' ') || undefined,
  })
  const inputClass = (name: string, withIcon = false) =>
    `w-full rounded-2xl border bg-white py-3 ${withIcon ? 'pl-11' : 'pl-4'} pr-4 text-sm text-[#14351F] placeholder-[#9AA5A0] shadow-sm outline-none transition focus:border-[#2E8B57] focus:ring-4 focus:ring-[#2E8B57]/15 disabled:cursor-not-allowed disabled:bg-[#F4F6F4] ${
      err(name) ? 'border-red-300' : 'border-[#E2E8E3]'
    }`

  const fullAddress = formatPhAddress({
    houseNumber: watch('house_number'),
    street: watch('street'),
    barangay: barangayName,
    municipality: town?.name,
    province,
    zip: watch('zip_code'),
  })

  return (
    <div className="space-y-4">
      <div className="grid gap-4 sm:grid-cols-2">
        <AddressField label="Country" htmlFor={id('country')}>
          <input id={id('country')} value={COUNTRY} readOnly aria-readonly="true" className={`${inputClass('country')} bg-[#F4F6F4] text-[#5B6A60]`} />
        </AddressField>
        <AddressField required label="Province" htmlFor={id('province')} error={errorOf('province')}>
          <select
            id={id('province')}
            {...register('province', { onChange: () => clear('municipality_id', barangayField, 'zip_code') })}
            className={inputClass('province')}
            {...a11y('province')}
          >
            <option value="">Select</option>
            {provinces.map((p) => <option key={p} value={p}>{p}</option>)}
          </select>
        </AddressField>
        <AddressField required label="Municipality" htmlFor={id('municipality')} error={errorOf('municipality_id')}>
          <select
            id={id('municipality')}
            {...register('municipality_id', { onChange: () => clear(barangayField, 'zip_code') })}
            disabled={!province}
            className={inputClass('municipality_id')}
            {...a11y('municipality_id', municipalityHintId)}
          >
            <option value="">{province ? 'Select' : 'Choose a province first'}</option>
            {towns.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}
          </select>
        </AddressField>
        <AddressField required label="Barangay" htmlFor={id('barangay')} error={errorOf(barangayField)}>
          <select
            id={id('barangay')}
            {...register(barangayField)}
            disabled={!town}
            className={inputClass(barangayField)}
            {...a11y(barangayField)}
          >
            <option value="">{town ? 'Select' : 'Choose a municipality first'}</option>
            {barangays.map((b) => (
              <option key={b.id} value={barangayField === 'barangay' ? b.name : String(b.id)}>{b.name}</option>
            ))}
          </select>
        </AddressField>
        <AddressField label={<>House No. <span className="font-normal text-[#7A867F]">(optional)</span></>} htmlFor={id('house-number')} error={errorOf('house_number')}>
          <input id={id('house-number')} autoComplete="address-line2" maxLength={50} {...register('house_number')} className={inputClass('house_number')} placeholder="e.g. 12" {...a11y('house_number')} />
        </AddressField>
        <AddressField label={<>ZIP Code <span className="font-normal text-[#7A867F]">(optional)</span></>} htmlFor={id('zip')} error={errorOf('zip_code') ?? <p id={id('zip-hint')} className="mt-1.5 text-xs text-[#7A867F]">Type your 4-digit ZIP code; it is not filled in for you yet.</p>}>
          <input id={id('zip')} inputMode="numeric" autoComplete="postal-code" maxLength={4} {...register('zip_code')} className={inputClass('zip_code')} placeholder="4 digits" {...a11y('zip_code', err('zip_code') ? undefined : id('zip-hint'))} />
        </AddressField>
      </div>
      <AddressField required label="Street / Sitio / Purok" htmlFor={id('street')} error={errorOf('street')}>
        <div className="relative"><MapPin className="pointer-events-none absolute left-4 top-1/2 h-4 w-4 -translate-y-1/2 text-[#2E8B57]" aria-hidden="true" />
          <input id={id('street')} autoComplete="address-line1" maxLength={200} {...register('street')} className={inputClass('street', true)} placeholder="e.g. Purok 3, Rizal Street" {...a11y('street')} /></div>
      </AddressField>
      <p className="rounded-2xl bg-[#F6F8F4] px-4 py-3 text-xs text-[#3B4A40]" aria-live="polite">
        <span className="font-semibold text-[#14351F]">Full address: </span>
        <span data-testid={id('full-address')}>{fullAddress}</span>
      </p>
    </div>
  )
}

function AddressField({ label, htmlFor, error, children, required = false }: { label: ReactNode; htmlFor: string; error?: ReactNode; children: ReactNode; required?: boolean }) {
  return (
    <div className="min-w-0">
      <label className={`mb-1.5 block text-sm font-semibold text-[#14351F] ${required ? REQUIRED_LABEL : ''}`} htmlFor={htmlFor}>{label}</label>
      {children}
      {error}
    </div>
  )
}
