import { useState, useEffect, useCallback, useRef } from 'react'
import { Navigate, useNavigate, useSearchParams } from 'react-router-dom'
import { useForm, type FieldErrors } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { readApiError, sendRegistrationCode } from '@/features/auth/services/registration-code'
import { usePendingRegistration } from '@/features/auth/services/pending-registration'
import { createAvailabilityStore, markTaken, useAvailabilityCheck, withAvailability } from '@/features/auth/services/registration-availability'
import { MINIMUM_AGE, NAME_MESSAGE, NAME_PATTERN, PH_MOBILE_MESSAGE, birthdateProblem, isPhMobile, normalizePhMobile } from '@/features/auth/services/registration-rules'
import { STREET_MESSAGE, ZIP_MESSAGE, ZIP_PATTERN, joinStreet } from '@/features/auth/services/ph-address'
import { usePersistFormRHF } from '@/shared/hooks/use-persist-form-rhf'
import { get } from '@/shared/services/api'
import TouristSignUp from '@/features/auth/components/TouristSignUp'
import BusinessOwnerSignUp from '@/features/auth/components/BusinessOwnerSignUp'

interface Municipality {
  id: number
  name: string
  slug: string
  province?: string | null
  barangays: { id: number; name: string }[]
}

const NATIONALITIES = [
  'Filipino', 'Afghan', 'Albanian', 'Algerian', 'American', 'Andorran', 'Angolan', 'Antiguans', 'Argentinean', 'Armenian',
  'Australian', 'Austrian', 'Azerbaijani', 'Bahamian', 'Bahraini', 'Bangladeshi', 'Barbadian', 'Barbudans', 'Batswana',
  'Belarusian', 'Belgian', 'Belizean', 'Beninese', 'Bhutanese', 'Bolivian', 'Bosnian', 'Brazilian', 'British', 'Bruneian',
  'Bulgarian', 'Burkinabe', 'Burmese', 'Burundian', 'Cambodian', 'Cameroonian', 'Canadian', 'Cape Verdean', 'Central African',
  'Chadian', 'Chilean', 'Chinese', 'Colombian', 'Comoran', 'Congolese', 'Costa Rican', 'Croatian', 'Cuban', 'Cypriot',
  'Czech', 'Danish', 'Djiboutian', 'Dominican', 'Dutch', 'East Timorese', 'Ecuadorian', 'Egyptian', 'Emirian', 'Equatorial Guinean',
  'Eritrean', 'Estonian', 'Ethiopian', 'Fijian', 'Finnish', 'French', 'Gabonese', 'Gambian', 'Georgian', 'German', 'Ghanaian',
  'Greek', 'Grenadian', 'Guatemalan', 'Guinea-Bissauan', 'Guinean', 'Guyanese', 'Haitian', 'Herzegovinian', 'Honduran',
  'Hungarian', 'I-Kiribati', 'Icelander', 'Indian', 'Indonesian', 'Iranian', 'Iraqi', 'Irish', 'Israeli', 'Italian',
  'Ivorian', 'Jamaican', 'Japanese', 'Jordanian', 'Kazakhstani', 'Kenyan', 'Kittian and Nevisian', 'Kuwaiti', 'Kyrgyz',
  'Laotian', 'Latvian', 'Lebanese', 'Liberian', 'Libyan', 'Liechtensteiner', 'Lithuanian', 'Luxembourger', 'Macedonian',
  'Malagasy', 'Malawian', 'Malaysian', 'Maldivian', 'Malian', 'Maltese', 'Marshallese', 'Mauritanian', 'Mauritian',
  'Mexican', 'Micronesian', 'Moldovan', 'Monacan', 'Mongolian', 'Moroccan', 'Mosotho', 'Motswana', 'Mozambican', 'Namibian',
  'Nauruan', 'Nepalese', 'New Zealander', 'Nicaraguan', 'Nigerian', 'Nigerien', 'North Korean', 'Northern Irish', 'Norwegian',
  'Omani', 'Pakistani', 'Palauan', 'Panamanian', 'Papua New Guinean', 'Paraguayan', 'Peruvian', 'Polish', 'Portuguese',
  'Qatari', 'Romanian', 'Russian', 'Rwandan', 'Saint Lucian', 'Salvadoran', 'Samoan', 'San Marinese', 'Sao Tomean', 'Saudi',
  'Scottish', 'Senegalese', 'Serbian', 'Seychellois', 'Sierra Leonean', 'Singaporean', 'Slovakian', 'Slovenian', 'Solomon Islander',
  'Somali', 'South African', 'South Korean', 'Spanish', 'Sri Lankan', 'Sudanese', 'Surinamer', 'Swazi', 'Swedish', 'Swiss',
  'Syrian', 'Taiwanese', 'Tajik', 'Tanzanian', 'Thai', 'Togolese', 'Tongan', 'Trinidadian or Tobagonian', 'Tunisian', 'Turkish',
  'Tuvaluan', 'Ugandan', 'Ukrainian', 'Uruguayan', 'Uzbekistani', 'Venezuelan', 'Vietnamese', 'Welsh', 'Yemenite', 'Zambian',
  'Zimbabwean',
]

const passwordRule = z
  .string()
  .min(8, 'Password must be at least 8 characters')
  .regex(/[a-z]/, 'Must include a lowercase letter')
  .regex(/[A-Z]/, 'Must include an uppercase letter')
  .regex(/[0-9]/, 'Must include a number')
  .regex(/[^A-Za-z0-9]/, 'Must include a symbol')

/** Required, a real date, not in the future, and old enough for the role. */
const birthdateRule = (minimumAge: number) => z
  .string()
  .min(1, 'Birthdate is required')
  .superRefine((value, ctx) => {
    const problem = birthdateProblem(value, minimumAge)
    if (problem) ctx.addIssue({ code: z.ZodIssueCode.custom, message: problem })
  })

/** Letters (with ñ and accents), spaces, hyphens, apostrophes, periods. */
const nameRule = (requiredMessage: string) => z.string().trim().min(1, requiredMessage).regex(NAME_PATTERN, NAME_MESSAGE)
const optionalNameRule = z.string().optional().refine((value) => !value || !value.trim() || NAME_PATTERN.test(value.trim()), NAME_MESSAGE)

const mobileRule = (requiredMessage: string) => z
  .string()
  .min(1, requiredMessage)
  .refine(isPhMobile, PH_MOBILE_MESSAGE)

const touristSchema = z.object({
  role: z.literal('tourist'),
  first_name: nameRule('First name is required'),
  middle_name: optionalNameRule,
  last_name: nameRule('Last name is required'),
  date_of_birth: birthdateRule(MINIMUM_AGE.tourist),
  email: z.string()
    .email('Please enter a valid email')
    .refine((value) => value.toLowerCase().endsWith('@gmail.com'), 'Tourist accounts require a Gmail address ending in @gmail.com'),
  mobile_number: mobileRule('Phone number is required'),
  password: passwordRule,
  password_confirmation: z.string(),
}).refine((d) => d.password === d.password_confirmation, {
  message: 'Passwords do not match',
  path: ['password_confirmation'],
})

const businessOwnerSchema = z.object({
  role: z.literal('business_owner'),
  step: z.number(),
  first_name: nameRule('First name is required'),
  middle_name: optionalNameRule,
  last_name: nameRule('Last name is required'),
  date_of_birth: birthdateRule(MINIMUM_AGE.business_owner),
  sex: z.string().min(1, 'Sex is required'),
  nationality: z.string().min(1, 'Nationality is required'),
  email: z.string().email('Please enter a valid email'),
  mobile_number: mobileRule('Contact number is required'),
  // The shared address form (PhAddressFields). House No. and street are sent
  // together as house_no_street; barangay, municipality and province are not
  // copied into it.
  province: z.string().min(1, 'Province is required'),
  municipality_id: z.coerce.number().min(1, 'Municipality is required'),
  barangay: z.string().min(1, 'Barangay is required'),
  house_number: z.string().max(50, 'Use at most 50 characters').optional(),
  street: z.string().trim().min(1, STREET_MESSAGE).max(200, 'Use at most 200 characters'),
  zip_code: z.string().optional().refine((v) => !v || ZIP_PATTERN.test(v), ZIP_MESSAGE),
  government_id_type: z.string().min(1, 'ID type is required'),
  government_id_number: z.string().min(1, 'ID number is required'),
  password: passwordRule,
  password_confirmation: z.string(),
}).refine((d) => d.password === d.password_confirmation, {
  message: 'Passwords do not match',
  path: ['password_confirmation'],
})

type TouristForm = z.infer<typeof touristSchema>
type BusinessOwnerForm = z.infer<typeof businessOwnerSchema>
type FormData = TouristForm | BusinessOwnerForm

/** Which business-owner step holds each field, to send the owner back to a mistake. */
const OWNER_FIELD_STEP: Record<string, number> = {
  first_name: 1, middle_name: 1, last_name: 1, date_of_birth: 1, sex: 1,
  nationality: 1, email: 1, mobile_number: 1,
  province: 2, municipality_id: 2, barangay: 2, house_number: 2, street: 2, house_no_street: 2, zip_code: 2,
  government_id_type: 3, government_id_number: 3, valid_id_front: 3, valid_id_back: 3, selfie_holding_id: 3,
  password: 4, password_confirmation: 4,
}

export default function RegisterPage() {
  const [searchParams] = useSearchParams()
  const requestedRole = searchParams.get('role')
  const role: 'tourist' | 'business_owner' = requestedRole === 'business_owner' ? 'business_owner' : 'tourist'
  const [step, setStep] = useState(1)
  const [error, setError] = useState('')
  const [municipalities, setMunicipalities] = useState<Municipality[]>([])
  const [idFront, setIdFront] = useState<File | null>(null)
  const [idBack, setIdBack] = useState<File | null>(null)
  const [selfie, setSelfie] = useState<File | null>(null)
  const startPending = usePendingRegistration((s) => s.start)
  const navigate = useNavigate()
  // Emails and numbers the server already said are taken (2026-12-05).
  const availability = useRef(createAvailabilityStore()).current

  const form = useForm<FormData>({
    // Check each field as it is typed, not only on submit.
    mode: 'onChange',
    resolver: withAvailability(zodResolver((role === 'tourist' ? touristSchema : businessOwnerSchema) as any), availability),
    defaultValues: {
      role,
      step: 1,
      email: '',
      password: '',
      password_confirmation: '',
      first_name: '',
      middle_name: '',
      last_name: '',
      date_of_birth: '',
      mobile_number: '',
      ...(role === 'business_owner'
        ? {
            sex: '',
            nationality: '',
            province: '',
            municipality_id: 0,
            barangay: '',
            house_number: '',
            street: '',
            zip_code: '',
            government_id_type: '',
            government_id_number: '',
          }
        : {}),
    } as FormData,
  })

  // A taken email or mobile number shows under its field as it is typed.
  useAvailabilityCheck({ form, role, store: availability })

  // The draft is removed by RegisterVerifyPage once the account exists.
  usePersistFormRHF({
    draftKey: `register-${role}`,
    formId: 'register',
    form,
    onRestored: useCallback(() => {
      const savedStep = form.getValues('step' as never) as unknown as number
      if (savedStep && savedStep > 1) setStep(savedStep)
    }, [form]),
  })

  // Back from the code page ("Change email or details", or a problem with the
  // details): put everything back, including the password and ID photos that
  // the draft never keeps. Re-applied on every run (React StrictMode runs
  // effects twice) and cleared right after.
  useEffect(() => {
    const { pending, returnErrors, clear } = usePendingRegistration.getState()
    if (!pending || pending.role !== role) return
    form.reset({ ...form.getValues(), ...pending.values } as FormData)
    setIdFront(pending.files.front)
    setIdBack(pending.files.back)
    setSelfie(pending.files.selfie)
    if (returnErrors?.form) setError(returnErrors.form[0] ?? '')
    else if (returnErrors) showServerErrors(returnErrors)
    else if (role === 'business_owner') setStep(1)
    const timer = setTimeout(clear, 0)
    return () => clearTimeout(timer)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [role])

  useEffect(() => {
    if (role === 'business_owner') {
      get<Municipality[]>('/municipalities')
        .then(setMunicipalities)
        .catch(() => {})
    }
  }, [role])

  const firstFieldError = (errors: FieldErrors<FormData>) => {
    for (const [key, value] of Object.entries(errors)) {
      const message = value?.message
      if (typeof message === 'string' && message) return { field: key, message }
    }
    return null
  }

  const onInvalid = (errors: FieldErrors<FormData>) => {
    const first = firstFieldError(errors)
    if (role === 'business_owner' && first?.field) {
      const targetStep = OWNER_FIELD_STEP[first.field]
      if (targetStep && targetStep !== step) setStep(targetStep)
    }
    setError(first?.message || 'Please complete all required fields.')
  }

  /** Show server field errors on the form (and the owner's step that holds them). */
  const showServerErrors = (errors: Record<string, string[]>) => {
    for (const [field, messages] of Object.entries(errors)) {
      // house_no_street is typed as House No. + Street: show its error on the street.
      const target = field === 'house_no_street' ? 'street' : field
      // An "already registered" answer stays on the field until its value changes.
      if ((field === 'email' || field === 'mobile_number') && messages[0]?.includes('already registered')) {
        markTaken(availability, field, form.getValues(field as never), messages[0])
      }
      if (messages[0] && field !== 'otp_code') form.setError(target as never, { type: 'server', message: messages[0] })
    }
    if (role === 'business_owner') {
      const target = Object.keys(errors).map((f) => OWNER_FIELD_STEP[f]).filter((n): n is number => !!n).sort((a, b) => a - b)[0]
      if (target) setStep(target)
    }
    setError(Object.values(errors)[0]?.[0] || 'Registration failed')
  }

  // Step one of creating the account: the details pass the form's checks, then
  // a code goes to the email and the code page takes over. Nothing is saved
  // until the code is entered there (RegisterVerifyPage).
  const onSubmit = async (data: FormData) => {
    setError('')
    const values: Record<string, unknown> = { ...data }
    if (values.role === 'business_owner') {
      // Only "House No., Street/Sitio/Purok": the locality has its own fields.
      values.house_no_street = joinStreet(values.house_number as string, values.street as string)
      values.zip_code = String(values.zip_code ?? '').trim()
    }
    const email = String(values.email).trim().toLowerCase()
    values.mobile_number = normalizePhMobile(String(values.mobile_number ?? ''))

    try {
      // The number goes along so a taken one is refused here, on the form.
      const sent = await sendRegistrationCode(email, role, String(values.mobile_number))
      startPending({
        role,
        values: { ...values, email },
        files: { front: idFront, back: idBack, selfie },
        email,
        retryAfter: sent.retry_after,
        sentAt: Date.now(),
      })
      navigate(`/register/verify?role=${role}`)
    } catch (err: unknown) {
      const apiError = readApiError(err)
      if (apiError.errors) showServerErrors(apiError.errors)
      else setError(apiError.message || 'We could not send the verification code. Please try again.')
    }
  }

  // The rider application has its own page (with the code step built in).
  if (requestedRole === 'rider') return <Navigate to="/register/rider" replace />

  // Business owner sign-up: same look as the sign-in page, five steps (2026-11-24).
  if (role === 'business_owner') {
    return (
      <BusinessOwnerSignUp
          form={form}
          step={step}
          onStepChange={setStep}
          municipalities={municipalities}
          nationalities={NATIONALITIES}
          files={{ front: idFront, back: idBack, selfie }}
          onFile={(kind, file) => (kind === 'front' ? setIdFront(file) : kind === 'back' ? setIdBack(file) : setSelfie(file))}
          onSubmit={onSubmit}
          onInvalid={onInvalid}
          error={error}
          onDismissError={() => setError('')}
        />
    )
  }

  // Tourist sign-up: same look as the sign-in page (2026-11-24). Errors show
  // under each field, so no extra banner for them; server errors still use it.
  return (
    <TouristSignUp
      form={form}
      onSubmit={onSubmit}
      onInvalid={() => setError('')}
      error={error}
      onDismissError={() => setError('')}
    />
  )
}
