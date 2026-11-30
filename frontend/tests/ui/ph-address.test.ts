import { describe, expect, it } from 'vitest'
import { formatPhAddress, joinStreet, municipalitiesIn, provincesOf, ZIP_PATTERN } from '@/features/auth/services/ph-address'

const towns = [
  { id: 2, name: 'Sablayan', province: 'Occidental Mindoro' },
  { id: 1, name: 'Bansud', province: 'Oriental Mindoro' },
  { id: 3, name: 'Gloria', province: 'Oriental Mindoro' },
  { id: 4, name: 'Nowhere', province: null },
]

describe('Philippine address helpers', () => {
  it('lists the provinces that have municipalities, A–Z, without blanks', () => {
    expect(provincesOf(towns)).toEqual(['Occidental Mindoro', 'Oriental Mindoro'])
  })

  it('filters municipalities by province', () => {
    expect(municipalitiesIn(towns, 'Oriental Mindoro').map((t) => t.name)).toEqual(['Bansud', 'Gloria'])
    expect(municipalitiesIn(towns, '')).toEqual([])
  })

  it('stores only "House No., Street" in house_no_street', () => {
    expect(joinStreet('12', 'Purok 3')).toBe('12, Purok 3')
    expect(joinStreet('', ' Sitio Malinis ')).toBe('Sitio Malinis')
    expect(joinStreet(undefined, undefined)).toBe('')
  })

  it('builds the full address in one order and omits empty parts', () => {
    expect(formatPhAddress({
      houseNumber: '12', street: 'Purok 3', barangay: 'Poblacion', municipality: 'Bansud', province: 'Oriental Mindoro', zip: '1234',
    })).toBe('12, Purok 3, Poblacion, Bansud, Oriental Mindoro, 1234, Philippines')
    expect(formatPhAddress({ street: 'Purok 3', barangay: 'Poblacion', municipality: 'Bansud', province: 'Oriental Mindoro' }))
      .toBe('Purok 3, Poblacion, Bansud, Oriental Mindoro, Philippines')
    expect(formatPhAddress({})).toBe('Philippines')
  })

  it('does not repeat a locality already typed into an older saved street', () => {
    expect(formatPhAddress({
      street: 'Poblacion, Bansud, Oriental Mindoro, Purok 2', barangay: 'Poblacion', municipality: 'Bansud', province: 'Oriental Mindoro',
    })).toBe('Poblacion, Bansud, Oriental Mindoro, Purok 2, Philippines')
  })

  it('accepts only 4-digit ZIP codes', () => {
    expect(ZIP_PATTERN.test('1234')).toBe(true)
    for (const bad of ['123', '12345', '12a4', '']) expect(ZIP_PATTERN.test(bad)).toBe(false)
  })
})
