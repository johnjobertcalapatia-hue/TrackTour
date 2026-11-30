import { useEffect, useMemo, useState, type ReactNode } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowLeft, BedDouble, ImagePlus, Save, Users, X } from 'lucide-react'
import { get, post, put } from '@/shared/services/api'
import { Alert } from '@/shared/components/Alert'
import { DashboardSkeleton } from '@/shared/components/Skeleton'
import { cn, toAssetUrl } from '@/shared/utils'
import { fieldErrors } from '@/features/business-owner/services/resort-offerings'
import {
  EMPTY_ROOM_TYPE, amenityList, roomTypeFormData, roomTypeToForm, useActiveHotel, type HotelRoomType, type RoomTypeFormValues,
} from '@/features/business-owner/services/hotel-room-types'

const MAX_IMAGES = 8
const input = 'w-full rounded-xl border border-[#DDE5DF] bg-white px-3.5 py-2.5 text-sm text-[#17201A] placeholder-[#9CA3AF] transition focus:border-[#16803C] focus:outline-none focus:ring-2 focus:ring-[#16803C]/20'

function Field({ id, label, hint, error, children, className }: { id: string; label: string; hint?: string; error?: string; children: ReactNode; className?: string }) {
  return (
    <div className={className}>
      <label htmlFor={id} className="mb-1.5 block text-[13px] font-semibold text-[#3F4A43]">{label}</label>
      {children}
      {hint && !error && <p className="mt-1 text-xs text-[#7A857E]">{hint}</p>}
      {error && <p role="alert" className="mt-1 text-xs text-[#B91C1C]">{error}</p>}
    </div>
  )
}

function Card({ title, subtitle, children }: { title: string; subtitle?: string; children: ReactNode }) {
  return (
    <section className="rounded-[20px] border border-[#E2E8E3] bg-white p-5 shadow-[0_6px_18px_rgba(22,101,52,0.05)] sm:p-6">
      <div className="mb-5">
        <h2 className="text-base font-bold text-[#17201A]">{title}</h2>
        {subtitle && <p className="text-sm text-[#647067]">{subtitle}</p>}
      </div>
      <div className="space-y-4">{children}</div>
    </section>
  )
}

/**
 * Hotels Phase 1: create / edit one room type — name, description, photos,
 * nightly rate, number of rooms, guests per room, bed configuration and
 * amenities. No cottage, booking-mode or pricing choices: a hotel room type is
 * always booked per night (the server enforces it).
 */
export default function BusinessOwnerHotelRoomTypeForm() {
  const { offeringId } = useParams()
  const editing = Boolean(offeringId)
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const { businessId, business, isHotel } = useActiveHotel()
  const [values, setValues] = useState<RoomTypeFormValues>(EMPTY_ROOM_TYPE)
  const [newImages, setNewImages] = useState<File[]>([])
  const [removeIds, setRemoveIds] = useState<number[]>([])
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState('')
  const [loadedId, setLoadedId] = useState<number | null>(null)

  const listKey = ['bo-resort-offerings', businessId]
  const { data, isLoading } = useQuery({
    queryKey: listKey,
    queryFn: () => get<{ offerings: HotelRoomType[] }>(`/business-owner/businesses/${businessId}/resort-offerings`),
    enabled: Boolean(businessId && isHotel),
  })
  const current = editing ? data?.offerings.find((o) => String(o.id) === offeringId) ?? null : null

  useEffect(() => {
    if (current && loadedId !== current.id) {
      setValues(roomTypeToForm(current))
      setLoadedId(current.id)
    }
  }, [current, loadedId])

  const previews = useMemo(() => newImages.map((f) => {
    try {
      return URL.createObjectURL(f)
    } catch {
      return ''
    }
  }), [newImages])
  useEffect(() => () => previews.forEach((u) => u && URL.revokeObjectURL?.(u)), [previews])

  const set = <K extends keyof RoomTypeFormValues>(k: K, v: RoomTypeFormValues[K]) => setValues((prev) => ({ ...prev, [k]: v }))
  const keptImages = (current?.images ?? []).filter((img) => !removeIds.includes(img.id))
  const slotsLeft = MAX_IMAGES - keptImages.length - newImages.length

  const save = useMutation({
    mutationFn: () => {
      const body = roomTypeFormData(values, newImages, removeIds)
      const base = `/business-owner/businesses/${businessId}/resort-offerings`
      return editing ? put(`${base}/${offeringId}`, body) : post(base, body)
    },
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: listKey })
      navigate('/business-owner/hotel/room-types')
    },
    onError: (e) => {
      const fields = fieldErrors(e)
      // Server field names → this form's names.
      if (fields.inventory_quantity) fields.rooms = fields.inventory_quantity
      if (fields['attributes.bed_configuration']) fields.bed_configuration = fields['attributes.bed_configuration']
      if (fields['attributes.amenities']) fields.amenities = fields['attributes.amenities']
      setErrors(fields)
      setError((e as { response?: { data?: { message?: string } } })?.response?.data?.message ?? 'Could not save. Please check the form.')
    },
  })

  if (!isHotel) {
    return <Alert type="info" message={`Room types are for Hotel businesses${business ? `. "${business.name}" is a ${business.category}.` : '.'}`} />
  }
  if (isLoading) return <DashboardSkeleton />
  if (editing && !current) return <Alert type="error" message="This room type was not found. It may have been removed." />

  const price = Number(values.price)
  const previewPhoto = keptImages[0] ? toAssetUrl(keptImages[0].path) : previews[0] ?? ''
  const amenities = amenityList(values.amenities)

  return (
    <div className="pb-24">
      <Link to="/business-owner/hotel/room-types" className="inline-flex items-center gap-1.5 text-sm font-medium text-[#647067] hover:text-[#17201A]">
        <ArrowLeft className="h-4 w-4" aria-hidden="true" /> Room Types
      </Link>
      <div className="mt-2 mb-6">
        <h1 className="text-2xl font-bold text-[#17201A] lg:text-3xl">{editing ? `Edit ${current?.name}` : 'Add room type'}</h1>
        <p className="mt-1 text-sm text-[#647067]">One kind of room, its nightly rate and how many of them you have. Guests book the type; you choose the actual room.</p>
      </div>

      {error && <div className="mb-5"><Alert type="error" message={error} onDismiss={() => setError('')} /></div>}

      <form id="room-type-form" onSubmit={(e) => { e.preventDefault(); setErrors({}); setError(''); save.mutate() }} noValidate
        className="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1fr)_320px]">
        <div className="min-w-0 space-y-5">
          <Card title="Room type" subtitle="What tourists read.">
            <Field id="name" label="Name" error={errors.name}>
              <input id="name" value={values.name} maxLength={150} onChange={(e) => set('name', e.target.value)} placeholder="e.g. Deluxe Queen" className={input} required />
            </Field>
            <Field id="description" label="Description" hint="Size, view, what's inside…" error={errors.description}>
              <textarea id="description" rows={3} value={values.description} onChange={(e) => set('description', e.target.value)} placeholder="e.g. 24 m² room with a balcony facing the bay." className={cn(input, 'resize-none')} />
            </Field>
            <div className="grid gap-4 sm:grid-cols-2">
              <Field id="bed_configuration" label="Beds" error={errors.bed_configuration}>
                <input id="bed_configuration" value={values.bed_configuration} maxLength={120} onChange={(e) => set('bed_configuration', e.target.value)} placeholder="e.g. 1 queen bed" className={input} />
              </Field>
              <Field id="amenities" label="Amenities" hint="Separate with commas." error={errors.amenities}>
                <input id="amenities" value={values.amenities} maxLength={200} onChange={(e) => set('amenities', e.target.value)} placeholder="e.g. Air conditioning, Wi-Fi, TV" className={input} />
              </Field>
            </div>
          </Card>

          <Card title="Photos" subtitle={`The first photo is the cover. Up to ${MAX_IMAGES}.`}>
            <ul className="grid grid-cols-3 gap-3 sm:grid-cols-4" aria-label="Room type photos">
              {keptImages.map((img, i) => (
                <li key={img.id} className="relative aspect-square overflow-hidden rounded-xl border border-[#E2E8E3] bg-[#F3F8F4]">
                  <img src={toAssetUrl(img.path)} alt="" className="h-full w-full object-cover" />
                  {i === 0 && <span className="absolute bottom-1.5 left-1.5 rounded-md bg-black/60 px-1.5 py-0.5 text-[10px] font-semibold text-white">Cover</span>}
                  <button type="button" onClick={() => setRemoveIds([...removeIds, img.id])} aria-label="Remove photo" className="absolute right-1.5 top-1.5 flex h-7 w-7 items-center justify-center rounded-full bg-black/60 text-white hover:bg-black/80">
                    <X className="h-4 w-4" />
                  </button>
                </li>
              ))}
              {newImages.map((f, i) => (
                <li key={`${f.name}-${i}`} className="relative aspect-square overflow-hidden rounded-xl border border-[#16803C]/40 bg-[#F0FAF3]">
                  {previews[i] ? <img src={previews[i]} alt="" className="h-full w-full object-cover" /> : <ImagePlus className="m-auto mt-6 h-6 w-6 text-[#16803C]/50" aria-hidden="true" />}
                  <button type="button" onClick={() => setNewImages(newImages.filter((_, j) => j !== i))} aria-label={`Remove ${f.name}`} className="absolute right-1.5 top-1.5 flex h-7 w-7 items-center justify-center rounded-full bg-black/60 text-white hover:bg-black/80">
                    <X className="h-4 w-4" />
                  </button>
                </li>
              ))}
              {slotsLeft > 0 && (
                <li>
                  <label className="relative flex aspect-square cursor-pointer flex-col items-center justify-center gap-1.5 rounded-xl border-2 border-dashed border-[#C9D6CD] text-xs font-medium text-[#647067] transition hover:border-[#16803C] hover:bg-[#F6FBF7] hover:text-[#16803C]">
                    <ImagePlus className="h-6 w-6" aria-hidden="true" />
                    Add photo
                    <input type="file" accept="image/jpeg,image/png,image/webp" multiple aria-label="Add photos" className="sr-only"
                      onChange={(e) => { setNewImages([...newImages, ...Array.from(e.target.files ?? []).slice(0, slotsLeft)]); e.target.value = '' }} />
                  </label>
                </li>
              )}
            </ul>
            {errors.images && <p role="alert" className="text-xs text-[#B91C1C]">{errors.images}</p>}
          </Card>

          <Card title="Rate & rooms" subtitle="One nightly rate per room type.">
            <div className="grid gap-4 sm:grid-cols-3">
              <Field id="price" label="Rate per night (₱)" error={errors.price}>
                <input id="price" type="number" min={0} step="0.01" inputMode="decimal" value={values.price} onChange={(e) => set('price', e.target.value)} className={input} placeholder="0.00" />
              </Field>
              {/* Hotels Phase 2: once the type has rooms, its active rooms set the number. */}
              <Field id="rooms" label="Number of rooms" error={errors.rooms}
                hint={current?.physical_rooms?.total ? `Set by your ${current.physical_rooms.active} active room${current.physical_rooms.active === 1 ? '' : 's'} — change them on Rooms.` : 'How many of this type can be booked a night.'}>
                <input id="rooms" type="number" min={1} value={values.rooms} onChange={(e) => set('rooms', e.target.value)} className={cn(input, current?.physical_rooms?.total ? 'bg-[#F3F4F6] text-[#647067]' : '')}
                  readOnly={Boolean(current?.physical_rooms?.total)} />
              </Field>
              <Field id="max_guests" label="Guests per room" error={errors.max_guests}>
                <input id="max_guests" type="number" min={1} max={20} value={values.max_guests} onChange={(e) => set('max_guests', e.target.value)} className={input} />
              </Field>
            </div>
          </Card>

          <Card title="Visibility">
            <label className="flex cursor-pointer items-start justify-between gap-4 rounded-xl border border-[#EEF2EF] px-4 py-3 hover:bg-[#FAFCFA]">
              <span>
                <span className="block text-sm font-semibold text-[#17201A]">Published</span>
                <span className="block text-xs text-[#647067]">Tourists see and book published room types. Leave off to keep it as a draft.</span>
              </span>
              <input type="checkbox" checked={values.is_published} onChange={(e) => set('is_published', e.target.checked)} className="mt-1 h-5 w-5 accent-[#16803C]" />
            </label>
          </Card>
        </div>

        <aside className="hidden xl:block" aria-label="Preview">
          <div className="sticky top-4 space-y-3">
            <p className="text-xs font-semibold uppercase tracking-wider text-[#647067]">How tourists see it</p>
            <div className="overflow-hidden rounded-[20px] border border-[#E2E8E3] bg-white">
              <div className="flex aspect-[4/3] items-center justify-center bg-gradient-to-br from-[#EAF6ED] to-[#F6F4EE]">
                {previewPhoto ? <img src={previewPhoto} alt="" className="h-full w-full object-cover" /> : <BedDouble className="h-10 w-10 text-[#16803C]/40" aria-hidden="true" />}
              </div>
              <div className="space-y-1.5 p-4">
                <p className="text-[11px] font-bold uppercase tracking-wide text-[#16803C]">Room type</p>
                <p className="text-base font-bold text-[#17201A]">{values.name.trim() || 'Room type name'}</p>
                <p className="text-sm font-bold text-[#126B32]">{price > 0 ? `₱${price.toLocaleString('en-PH', { maximumFractionDigits: 2 })} / night` : 'Set a nightly rate'}</p>
                <p className="flex flex-wrap gap-x-2 text-xs text-[#647067]">
                  {values.bed_configuration.trim() && <span>{values.bed_configuration.trim()}</span>}
                  {values.max_guests && <span className="inline-flex items-center gap-1"><Users className="h-3 w-3" aria-hidden="true" /> sleeps {values.max_guests}</span>}
                  {values.rooms && <span>{values.rooms} room{values.rooms === '1' ? '' : 's'}</span>}
                </p>
                {amenities.length > 0 && <p className="text-xs text-[#3F4A43]">{amenities.join(' · ')}</p>}
              </div>
            </div>
          </div>
        </aside>
      </form>

      <div className="fixed inset-x-0 bottom-0 z-30 border-t border-[#E2E8E3] bg-white/95 backdrop-blur lg:left-[264px]">
        <div className="mx-auto flex max-w-[1600px] items-center justify-end gap-3 px-4 py-3 sm:px-6">
          <Link to="/business-owner/hotel/room-types" className="rounded-xl border border-[#E2E8E3] px-5 py-2.5 text-sm font-semibold text-[#17201A] hover:bg-[#F3F8F4]">Cancel</Link>
          <button type="submit" form="room-type-form" disabled={save.isPending || values.name.trim() === ''}
            className="inline-flex items-center gap-2 rounded-xl bg-[#16803C] px-5 py-2.5 text-sm font-semibold text-white hover:bg-[#126B32] disabled:opacity-50">
            <Save className="h-4 w-4" aria-hidden="true" /> {save.isPending ? 'Saving…' : editing ? 'Save changes' : 'Create room type'}
          </button>
        </div>
      </div>
    </div>
  )
}
