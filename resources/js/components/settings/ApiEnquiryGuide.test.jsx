// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, expect, it, vi } from 'vitest'
import ApiEnquiryGuide, { buildCurlExample, buildFetchExample } from './ApiEnquiryGuide.jsx'

afterEach(() => {
  cleanup()
  vi.unstubAllEnvs()
  vi.restoreAllMocks()
})

const mappings = [
  {
    enquiry_type: 'admission',
    template_name: 'admission_enquiry',
    template_language: 'en_US',
    is_active: true,
    api_fields: ['name', 'branch', 'course', 'variables.interview_date'],
    media: { type: 'document', name: 'brochure.pdf' },
  },
  { enquiry_type: 'general', template_name: 'general_enquiry', template_language: 'en_US', is_active: true, api_fields: [] },
  { enquiry_type: 'inactive', is_active: false, api_fields: ['name'] },
]

it('generates examples from the mapped request fields', () => {
  vi.stubEnv('VITE_API_BASE_URL', 'https://crm.example.test/')

  for (const buildExample of [buildCurlExample, buildFetchExample]) {
    const example = buildExample(mappings)
    expect(example).toContain('https://crm.example.test/api/v1/enquiries')
    expect(example).toContain('"name": "Sample Customer"')
    expect(example).toContain('"branch": "North Campus"')
    expect(example).toContain('"course": "Computer Science"')
    expect(example).toContain('"variables": {\n    "interview_date": "Sample interview date"')
    expect(example).not.toMatch(/brochure|media_id|media_url/)
  }
})

it('updates field requirements and copies the selected example', async () => {
  const writeText = vi.fn().mockResolvedValue(undefined)
  const toast = { success: vi.fn(), error: vi.fn() }
  Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } })

  try {
    render(<ApiEnquiryGuide selectedKey={{ name: 'School CRM' }} mappings={mappings} toast={toast} />)
    expect(screen.getByRole('row', { name: /variables\.interview_date Required/ })).toBeTruthy()
    expect(screen.getByText('Media stays in the CRM')).toBeTruthy()
    expect(screen.getByText('Responses and retries')).toBeTruthy()
    expect(screen.queryByRole('option', { name: 'inactive' })).toBeNull()

    fireEvent.change(screen.getByRole('combobox', { name: 'Enquiry type' }), { target: { value: 'general' } })
    expect(screen.getByRole('row', { name: /name Optional/ })).toBeTruthy()
    expect(screen.queryByText('variables.interview_date')).toBeNull()
    fireEvent.click(screen.getByRole('button', { name: 'Copy cURL' }))

    await waitFor(() => expect(toast.success).toHaveBeenCalledWith('cURL example copied.'))
    expect(writeText).toHaveBeenCalledWith(expect.stringContaining('"enquiry_type": "general"'))
    expect(writeText.mock.calls[0][0]).not.toContain('"name"')
  } finally {
    delete navigator.clipboard
  }
})
