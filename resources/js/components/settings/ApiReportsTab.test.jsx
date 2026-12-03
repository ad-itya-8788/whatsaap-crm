// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, expect, it, vi } from 'vitest'
import api from '../../api/client.js'
import ApiReportsTab from './ApiReportsTab.jsx'

vi.mock('../../api/client.js', () => ({ default: { get: vi.fn() } }))
afterEach(cleanup)

it('applies school filters to both the table and the report summary and can reset them', async () => {
  api.get.mockImplementation((url, config) => {
    if (url.endsWith('/options')) {
      return Promise.resolve({ data: { application_name: ['School CRM'], enquiry_type: ['admissions'], template_name: [] } })
    }

    const filtered = config.params.status === 'failed'
    return Promise.resolve({ data: {
      summary: { total: filtered ? 0 : 1, successful: filtered ? 0 : 1 },
      report: {
        from: 1, last_page: 1, current_page: 1,
        data: filtered ? [] : [{ id: 9, recipient_name: 'Asha Parent', phone: '+15551234567', status: 'sent' }],
      },
    } })
  })

  render(<ApiReportsTab />)
  expect(await screen.findByText('Asha Parent')).toBeTruthy()
  fireEvent.change(screen.getByLabelText('Date range'), { target: { value: 'last7' } })
  fireEvent.change(screen.getByLabelText('Message status'), { target: { value: 'failed' } })
  fireEvent.change(screen.getByLabelText('API Application'), { target: { value: 'School CRM' } })
  fireEvent.click(screen.getByRole('button', { name: 'Apply Filters' }))
  expect(await screen.findByText('No messages match these filters.')).toBeTruthy()
  expect(screen.queryByText('Asha Parent')).toBeNull()
  expect(api.get).toHaveBeenCalledWith('/api/app/api-reports', expect.objectContaining({
    params: expect.objectContaining({ period: 'last7', status: 'failed', application_name: 'School CRM', page: 1 }),
  }))
  fireEvent.click(screen.getByRole('button', { name: 'Reset Filters' }))
  await waitFor(() => expect(screen.getByText('Asha Parent')).toBeTruthy())
})
