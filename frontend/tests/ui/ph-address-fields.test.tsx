import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { useForm } from 'react-hook-form'
import { describe, expect, it } from 'vitest'
import PhAddressFields from '@/features/auth/components/PhAddressFields'
import type { AddressMunicipality } from '@/features/auth/services/ph-address'

// Two provinces, so the cascade can be exercised (the live data has one).
const TOWNS: AddressMunicipality[] = [
  { id: 1, name: 'Bansud', province: 'Oriental Mindoro', barangays: [{ id: 11, name: 'Poblacion' }, { id: 12, name: 'Malo' }] },
  { id: 2, name: 'Gloria', province: 'Oriental Mindoro', barangays: [{ id: 21, name: 'Agos' }] },
  { id: 3, name: 'Sablayan', province: 'Occidental Mindoro', barangays: [{ id: 31, name: 'Buenavista' }] },
]

let values: Record<string, unknown> = {}

function Harness({ towns = TOWNS, barangayField = 'barangay_id' as 'barangay' | 'barangay_id', initial = {} }: { towns?: AddressMunicipality[]; barangayField?: 'barangay' | 'barangay_id'; initial?: Record<string, string> }) {
  const form = useForm({ defaultValues: { province: '', municipality_id: '', barangay: '', barangay_id: '', house_number: '', street: '', zip_code: '', ...initial } })
  values = form.watch()
  return <PhAddressFields form={form} municipalities={towns} barangayField={barangayField} idPrefix="t" />
}

const pick = (label: string | RegExp, value: string) => fireEvent.change(screen.getByLabelText(label), { target: { value } })
const options = (label: string) => within(screen.getByLabelText(label)).getAllByRole('option').map((o) => o.textContent)

describe('Shared Philippine address form', () => {
  it('cascades province → municipality → barangay from the given records', () => {
    render(<Harness />)
    expect(screen.getByLabelText('Country')).toHaveValue('Philippines')
    expect(options('Province')).toEqual(['Select', 'Occidental Mindoro', 'Oriental Mindoro'])
    expect(screen.getByLabelText('Municipality')).toBeDisabled()
    expect(screen.getByLabelText('Barangay')).toBeDisabled()

    pick('Province', 'Oriental Mindoro')
    expect(options('Municipality')).toEqual(['Select', 'Bansud', 'Gloria'])
    pick('Municipality', '1')
    expect(options('Barangay')).toEqual(['Select', 'Poblacion', 'Malo'])
    pick('Barangay', '12')
    expect(values.barangay_id).toBe('12')
  })

  it('changing the province clears the municipality, barangay and ZIP', () => {
    render(<Harness />)
    pick('Province', 'Oriental Mindoro'); pick('Municipality', '1'); pick('Barangay', '11'); pick(/ZIP Code/, '1234')
    pick('Province', 'Occidental Mindoro')
    expect(values).toMatchObject({ province: 'Occidental Mindoro', municipality_id: '', barangay_id: '', zip_code: '' })
    expect(options('Municipality')).toEqual(['Select', 'Sablayan'])
    expect(screen.getByLabelText('Barangay')).toBeDisabled()
  })

  it('changing the municipality clears the barangay (and the ZIP typed for the old town)', () => {
    render(<Harness />)
    pick('Province', 'Oriental Mindoro'); pick('Municipality', '1'); pick('Barangay', '11'); pick(/ZIP Code/, '1234')
    pick('Municipality', '2')
    expect(values).toMatchObject({ municipality_id: '2', barangay_id: '', zip_code: '' })
    expect(options('Barangay')).toEqual(['Select', 'Agos'])
  })

  it('never writes locality into the street, and builds the full address', () => {
    render(<Harness />)
    pick('Street / Sitio / Purok', 'Purok 3')
    pick('Province', 'Oriental Mindoro'); pick('Municipality', '1'); pick('Barangay', '11')
    pick('Barangay', '12')
    expect(screen.getByLabelText('Street / Sitio / Purok')).toHaveValue('Purok 3')
    pick(/House No/, '12')
    expect(screen.getByTestId('t-full-address')).toHaveTextContent('12, Purok 3, Malo, Bansud, Oriental Mindoro, Philippines')
  })

  it('the ZIP is typed and corrected by hand: never filled in automatically', () => {
    render(<Harness />)
    pick('Province', 'Oriental Mindoro'); pick('Municipality', '1')
    expect(screen.getByLabelText(/ZIP Code/)).toHaveValue('')
    pick(/ZIP Code/, '1243')
    pick(/ZIP Code/, '1234')
    expect(values.zip_code).toBe('1234')
    expect(screen.getByTestId('t-full-address')).toHaveTextContent('Bansud, Oriental Mindoro, 1234, Philippines')
  })

  it('chooses the only province, and keeps a restored municipality with its province', async () => {
    const { unmount } = render(<Harness towns={TOWNS.slice(0, 2)} />)
    await waitFor(() => expect(screen.getByLabelText('Province')).toHaveValue('Oriental Mindoro'))
    unmount()

    // A saved draft from before the province field: the municipality is kept.
    render(<Harness initial={{ municipality_id: '3', barangay_id: '31', street: 'Sitio Uno' }} />)
    await waitFor(() => expect(screen.getByLabelText('Province')).toHaveValue('Occidental Mindoro'))
    expect(screen.getByLabelText('Municipality')).toHaveValue('3')
    expect(screen.getByLabelText('Barangay')).toHaveValue('31')
    expect(screen.getByLabelText('Street / Sitio / Purok')).toHaveValue('Sitio Uno')
  })

  it('can hold the barangay by name (business owner) instead of id', () => {
    render(<Harness barangayField="barangay" />)
    pick('Province', 'Oriental Mindoro'); pick('Municipality', '1'); pick('Barangay', 'Malo')
    expect(values.barangay).toBe('Malo')
    expect(screen.getByTestId('t-full-address')).toHaveTextContent('Malo, Bansud')
  })

  it('marks the required fields', () => {
    render(<Harness />)
    for (const label of ['Province', 'Municipality', 'Barangay', 'Street / Sitio / Purok']) {
      expect(screen.getByLabelText(label)).toHaveAttribute('aria-required', 'true')
    }
    expect(screen.getByLabelText(/House No/)).not.toHaveAttribute('aria-required')
    expect(screen.getByLabelText(/ZIP Code/)).not.toHaveAttribute('aria-required')
  })
})
