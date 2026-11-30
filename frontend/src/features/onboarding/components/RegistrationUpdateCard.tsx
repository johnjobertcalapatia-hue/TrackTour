import { useState } from 'react'
import axios from 'axios'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { AlertTriangle, Loader2 } from 'lucide-react'
import { apiErrorMessage, post } from '@/shared/services/api'
import { plateProblem, temporaryIdProblem } from '@/features/onboarding/services/vehicle-rules'

const input =
  'w-full rounded-2xl border border-[#E2E8E3] bg-white px-4 py-3 text-sm text-[#14351F] outline-none transition focus:border-[#2E8B57] focus:ring-4 focus:ring-[#2E8B57]/15'

/**
 * Registration policy (2026-11-30): a motorized vehicle is activated only with a
 * valid registration. While it blocks activation, the rider updates just the
 * registration (renewed, or completed with its plate) without losing progress.
 */
export default function RegistrationUpdateCard({ reason, hasPlate, awaitingPlate = false }: { reason: string; hasPlate: boolean; awaitingPlate?: boolean }) {
  const queryClient = useQueryClient()
  const [open, setOpen] = useState(false)
  const [form, setForm] = useState({ status: 'registered', expiry: '', plate: '', tempType: 'mv_file', tempId: '' })
  const [files, setFiles] = useState<{ or_image?: File | null; cr_image?: File | null; temporary_plate_photo?: File | null }>({})
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [done, setDone] = useState('')

  const save = useMutation({
    mutationFn: () => {
      const body = new FormData()
      body.append('vehicle_registration_status', form.status)
      if (form.status !== 'in_process' && form.expiry) body.append('vehicle_registration_expiry', form.expiry)
      if (form.plate.trim()) body.append('vehicle_plate_number', form.plate.trim())
      else if (form.tempId.trim()) {
        body.append('vehicle_temporary_id_type', form.tempType)
        body.append('vehicle_mv_file_number', form.tempId.trim())
      }
      if (files.or_image) body.append('or_image', files.or_image)
      if (files.cr_image) body.append('cr_image', files.cr_image)
      if (files.temporary_plate_photo) body.append('temporary_plate_photo', files.temporary_plate_photo)
      return post('/rider/onboarding/registration', body)
    },
    onSuccess: () => {
      setDone('Registration updated. The Tourism Office will check it.')
      setOpen(false)
      queryClient.invalidateQueries({ queryKey: ['rider-onboarding'] })
    },
    onError: (e) => {
      if (axios.isAxiosError(e) && e.response?.status === 422) {
        const errs = (e.response.data as { errors?: Record<string, string[]> }).errors ?? {}
        setErrors(Object.fromEntries(Object.entries(errs).map(([k, v]) => [k, v[0] ?? ''])))
      }
    },
  })

  const submit = () => {
    const e: Record<string, string> = {}
    if (form.status !== 'in_process' && !form.expiry) e.vehicle_registration_expiry = 'Enter the registration expiry date from your OR.'
    const p = form.plate.trim() ? plateProblem(form.plate) : null
    if (p) e.vehicle_plate_number = p
    if (!hasPlate && form.status === 'registered' && !form.plate.trim()) {
      // Registered now: the plate, or the temporary plate's MV File / conduction sticker number with its photo.
      if (!form.tempId.trim()) e.vehicle_plate_number = 'Enter the plate number, or the MV File / conduction sticker number of your temporary plate.'
      else {
        const t = temporaryIdProblem(form.tempType, form.tempId)
        if (t) e.vehicle_mv_file_number = t
        if (!files.temporary_plate_photo) e.temporary_plate_photo = 'Upload a photo of your temporary plate.'
      }
    }
    setErrors(e)
    if (Object.keys(e).length === 0) save.mutate()
  }

  return (
    <div className="mb-6 rounded-2xl bg-[#FFF8E1] p-4 text-sm text-[#5C4A00]" role="status" aria-label="Vehicle registration">
      <p className="flex items-start gap-2 font-semibold"><AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" /> {reason.replace('Ask the rider to', 'Please')}</p>
      <p className="mt-1">
        {awaitingPlate
          ? 'Your registration is in order. You can continue your onboarding; you can accept bookings or deliveries once the Tourism Office has checked your OR/CR and temporary plate. When your plate is released, add it here.'
          : "You can continue your onboarding, but you can't accept bookings or deliveries until your vehicle has a valid registration."}
      </p>
      {done && <p className="mt-2 font-semibold text-[#0B5D2E]">{done}</p>}
      {!open ? (
        <button type="button" onClick={() => setOpen(true)} className="mt-3 rounded-full bg-[#0B5D2E] px-4 py-2 text-sm font-bold text-white hover:bg-[#094A25]">{awaitingPlate ? 'Add my plate' : 'Update my registration'}</button>
      ) : (
        <div className="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
          <div>
            <label htmlFor="reg-status" className="mb-1 block font-semibold">Registration status</label>
            <select id="reg-status" value={form.status} onChange={(e) => setForm((f) => ({ ...f, status: e.target.value }))} className={input}>
              <option value="registered">Registered (current)</option>
              <option value="expired">Registration expired</option>
              <option value="in_process">Registration in process</option>
            </select>
          </div>
          {form.status !== 'in_process' && (
            <div>
              <label htmlFor="reg-expiry" className="mb-1 block font-semibold">Registration expiry</label>
              <input id="reg-expiry" type="date" value={form.expiry} onChange={(e) => setForm((f) => ({ ...f, expiry: e.target.value }))} className={input} />
              {errors.vehicle_registration_expiry && <p className="mt-1 text-xs text-red-600">{errors.vehicle_registration_expiry}</p>}
            </div>
          )}
          {!hasPlate && (
            <div>
              <label htmlFor="reg-plate" className="mb-1 block font-semibold">Plate number (if issued)</label>
              <input id="reg-plate" value={form.plate} onChange={(e) => setForm((f) => ({ ...f, plate: e.target.value.toUpperCase() }))} className={`${input} font-mono`} />
              {errors.vehicle_plate_number && <p className="mt-1 text-xs text-red-600">{errors.vehicle_plate_number}</p>}
            </div>
          )}
          {!hasPlate && !form.plate.trim() && form.status === 'registered' && (
            <>
              <div>
                <label htmlFor="reg-temp-type" className="mb-1 block font-semibold">Or, plate not released yet: temporary plate shows the</label>
                <select id="reg-temp-type" value={form.tempType} onChange={(e) => setForm((f) => ({ ...f, tempType: e.target.value }))} className={input}>
                  <option value="mv_file">MV File Number</option>
                  <option value="conduction_sticker">Conduction sticker number</option>
                </select>
              </div>
              <div>
                <label htmlFor="reg-temp-id" className="mb-1 block font-semibold">{form.tempType === 'mv_file' ? 'MV File Number' : 'Conduction sticker number'}</label>
                <input id="reg-temp-id" value={form.tempId} onChange={(e) => setForm((f) => ({ ...f, tempId: e.target.value.toUpperCase() }))} className={input} />
                {errors.vehicle_mv_file_number && <p className="mt-1 text-xs text-red-600">{errors.vehicle_mv_file_number}</p>}
              </div>
              <div>
                <label htmlFor="reg-temp-photo" className="mb-1 block font-semibold">Temporary plate photo</label>
                <input id="reg-temp-photo" type="file" accept="image/jpeg,image/png,image/webp" onChange={(e) => setFiles((f) => ({ ...f, temporary_plate_photo: e.target.files?.[0] ?? null }))} className="text-xs" />
                {errors.temporary_plate_photo && <p className="mt-1 text-xs text-red-600">{errors.temporary_plate_photo}</p>}
              </div>
            </>
          )}
          <div>
            <label htmlFor="reg-or" className="mb-1 block font-semibold">New Official Receipt (OR)</label>
            <input id="reg-or" type="file" accept="image/jpeg,image/png,image/webp,application/pdf" onChange={(e) => setFiles((f) => ({ ...f, or_image: e.target.files?.[0] ?? null }))} className="text-xs" />
          </div>
          <div>
            <label htmlFor="reg-cr" className="mb-1 block font-semibold">New Certificate of Registration (CR)</label>
            <input id="reg-cr" type="file" accept="image/jpeg,image/png,image/webp,application/pdf" onChange={(e) => setFiles((f) => ({ ...f, cr_image: e.target.files?.[0] ?? null }))} className="text-xs" />
          </div>
          {save.isError && Object.keys(errors).length === 0 && <p className="text-xs text-red-600 sm:col-span-2">{apiErrorMessage(save.error)}</p>}
          <div className="flex gap-2 sm:col-span-2">
            <button type="button" onClick={submit} disabled={save.isPending} className="inline-flex items-center gap-2 rounded-full bg-[#0B5D2E] px-4 py-2 text-sm font-bold text-white disabled:opacity-50">
              {save.isPending && <Loader2 className="h-4 w-4 animate-spin" />} Save registration
            </button>
            <button type="button" onClick={() => setOpen(false)} className="rounded-full px-4 py-2 text-sm font-semibold ring-1 ring-[#E2C877]">Cancel</button>
          </div>
        </div>
      )}
    </div>
  )
}
