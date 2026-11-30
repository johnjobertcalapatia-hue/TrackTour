import { useActiveBusinessId } from './use-active-business-id'
import { useBusinessOwnerStore } from './business-owner-store'
import type { OwnerOffering } from './resort-offerings'

/**
 * Hotels Phase 1: a hotel's room types are resort-engine offerings that are
 * always a room, sold per night, by number of rooms (the server enforces it).
 * The owner sets only the room details; bed configuration and amenities are
 * display-only `attributes`.
 */
export interface HotelRoomType extends OwnerOffering {
  attributes?: { bed_configuration?: string; amenities?: string } | Record<string, never> | null
  /** Hotels Phase 2: physical rooms of this type (once it has any, they set its count). */
  physical_rooms?: { total: number; active: number }
}

/** Hotels Phase 2: one physical room, as GET …/hotel-rooms returns it. */
export interface HotelRoomRow {
  id: number
  identifier: string
  floor: string | null
  details: string | null
  status: 'active' | 'inactive'
  resort_offering_id: number
  room_type: string | null
  /** inactive · under maintenance tonight · available */
  state: 'available' | 'maintenance' | 'inactive'
  maintenance: { id: number; start_date: string; end_date: string; back_in_service: string; reason: string; current: boolean }[]
}

export interface HotelRoomsPayload {
  today: string
  rooms: HotelRoomRow[]
  room_types: { id: number; name: string; price: number; max_guests: number | null; inventory_quantity: number; is_published: boolean; rooms: number; active_rooms: number; in_service_tonight: number }[]
}

/** "101, 102, 103" (commas, semicolons or one per line) → ['101', '102', '103']. */
export const splitRoomNumbers = (v: string) => v.split(/[\n,;]+/).map((x) => x.trim()).filter(Boolean)

export interface RoomTypeFormValues {
  name: string
  description: string
  price: string
  rooms: string
  max_guests: string
  bed_configuration: string
  amenities: string
  is_published: boolean
}

export const EMPTY_ROOM_TYPE: RoomTypeFormValues = {
  name: '', description: '', price: '', rooms: '1', max_guests: '2', bed_configuration: '', amenities: '', is_published: false,
}

export function roomTypeToForm(o: HotelRoomType): RoomTypeFormValues {
  const attrs = (o.attributes ?? {}) as { bed_configuration?: string; amenities?: string }
  return {
    name: o.name,
    description: o.description ?? '',
    price: String(o.price ?? ''),
    rooms: String(o.inventory_quantity ?? 1),
    max_guests: o.max_guests != null ? String(o.max_guests) : '',
    bed_configuration: attrs.bed_configuration ?? '',
    amenities: attrs.amenities ?? '',
    is_published: o.is_published,
  }
}

/**
 * Multipart body for POST/PUT …/resort-offerings. Always sends the attributes
 * (the server replaces them on every save), so publishing from the list keeps
 * the bed configuration and amenities.
 */
export function roomTypeFormData(v: RoomTypeFormValues, newImages: File[] = [], removeImageIds: number[] = []): FormData {
  const fd = new FormData()
  fd.append('category', 'room')
  fd.append('booking_mode', 'overnight')
  fd.append('pricing_basis', 'per_night')
  fd.append('inventory_mode', 'units')
  fd.append('name', v.name.trim())
  if (v.description.trim()) fd.append('description', v.description.trim())
  fd.append('price', v.price.trim() || '0')
  fd.append('inventory_quantity', v.rooms.trim())
  if (v.max_guests.trim()) fd.append('max_guests', v.max_guests.trim())
  if (v.bed_configuration.trim()) fd.append('attributes[bed_configuration]', v.bed_configuration.trim())
  if (v.amenities.trim()) fd.append('attributes[amenities]', v.amenities.trim())
  fd.append('is_published', v.is_published ? '1' : '0')
  newImages.forEach((f) => fd.append('images[]', f))
  removeImageIds.forEach((id) => fd.append('remove_image_ids[]', String(id)))
  return fd
}

export function toggleRoomTypePublished(o: HotelRoomType): FormData {
  return roomTypeFormData({ ...roomTypeToForm(o), is_published: !o.is_published })
}

/** Amenities typed as "Air conditioning, Wi-Fi, TV" → ['Air conditioning', 'Wi-Fi', 'TV']. */
export const amenityList = (v?: string | null) => String(v ?? '').split(/[\n,;]+/).map((x) => x.trim()).filter(Boolean)

/** The owner's active business and whether it is a Hotel (category name, never id). */
export function useActiveHotel() {
  const businessId = useActiveBusinessId()
  const businesses = useBusinessOwnerStore((s) => s.businesses)
  const business = businesses.find((b) => b.id === businessId) ?? null
  const isHotel = (business?.category ?? '').toLowerCase() === 'hotel'
  return { businessId, business, isHotel }
}
