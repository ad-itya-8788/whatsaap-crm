// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, expect, it, vi } from 'vitest'
import EnquiryForm from '../../api_setup/frontend_api/EnquiryForm.jsx'

afterEach(() => {
  cleanup()
  vi.unstubAllGlobals()
})

function mockEnquiryApi(typesResponse) {
  const fetch = vi.fn()
    .mockResolvedValueOnce({ ok: true, json: async () => typesResponse })
    .mockResolvedValueOnce({ ok: true, status: 201, json: async () => ({ data: { message_id: 1, status: 'accepted' } }) })
  vi.stubGlobal('fetch', fetch)
  vi.stubGlobal('crypto', { randomUUID: () => 'sample-enquiry-id' })
  return fetch
}

it('collects only the selected template’s fields and submits custom text as variables', async () => {
  const fetch = mockEnquiryApi({
    data: ['admission', 'general'],
    fields: { admission: ['branch', 'variables.interview_date'], general: [] },
  })
  render(<EnquiryForm />)

  await screen.findByRole('option', { name: 'Admission' })
  expect(fetch).toHaveBeenCalledWith('/api/v1/enquiry-types?include=fields', expect.anything())
  const type = screen.getByRole('combobox', { name: /Enquiry Type/ })
  fireEvent.change(type, { target: { value: 'general' } })
  expect(screen.queryByRole('textbox', { name: 'Parent Name' })).toBeNull()
  expect(screen.queryByRole('textbox', { name: 'Branch' })).toBeNull()

  fireEvent.change(type, { target: { value: 'admission' } })
  fireEvent.change(screen.getByRole('textbox', { name: 'Branch' }), { target: { value: 'North Campus' } })
  fireEvent.change(screen.getByRole('textbox', { name: 'Interview Date' }), { target: { value: 'Monday' } })
  fireEvent.change(screen.getByRole('textbox', { name: /Parent Mobile Number/ }), { target: { value: '9876543210' } })
  fireEvent.click(screen.getByRole('checkbox'))
  fireEvent.click(screen.getByRole('button', { name: 'Submit & Test API' }))

  await waitFor(() => expect(fetch).toHaveBeenCalledTimes(2))
  const [url, options] = fetch.mock.calls[1]
  expect(url).toBe('/api/v1/enquiries')
  expect(JSON.parse(options.body)).toEqual({
    consent: true,
    enquiry_id: 'sample-enquiry-id',
    enquiry_type: 'admission',
    phone: '+919876543210',
    branch: 'North Campus',
    variables: { interview_date: 'Monday' },
  })
  expect(await screen.findByText('Enquiry submitted successfully!')).toBeTruthy()
})

it('keeps the name input when an existing enquiry-types response lacks field metadata', async () => {
  mockEnquiryApi({ data: ['admission'] })
  render(<EnquiryForm />)

  await screen.findByRole('option', { name: 'Admission' })
  fireEvent.change(screen.getByRole('combobox', { name: /Enquiry Type/ }), { target: { value: 'admission' } })
  expect(screen.getByRole('textbox', { name: 'Parent Name' }).required).toBe(true)
})
