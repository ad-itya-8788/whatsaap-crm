// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, expect, test, vi } from 'vitest'
import BroadcastWizardPage from './BroadcastWizardPage.jsx'
import api from '../api/client.js'

const { toast, user } = vi.hoisted(() => ({
  toast: { error: vi.fn(), success: vi.fn() },
  user: { permissions: { broadcasts: ['create', 'send'], templates: ['manage'] } },
}))

vi.mock('@inertiajs/react', () => ({ router: { visit: vi.fn() } }))
vi.mock('../context/AuthContext.jsx', () => ({ useAuth: () => ({ user }) }))
vi.mock('../components/common/ToastProvider.jsx', () => ({ useToast: () => toast }))
vi.mock('../api/client.js', () => ({
  default: { get: vi.fn(), post: vi.fn() },
  csrf: vi.fn(),
  getCachedApiResponse: () => null,
  invalidateApiCache: vi.fn(),
}))

afterEach(cleanup)

test('shows template skeletons while options load and only shows empty state after success', async () => {
  let resolveOptions
  api.get.mockImplementation(() => new Promise((resolve) => { resolveOptions = resolve }))

  const { container } = render(<BroadcastWizardPage />)

  expect(container.querySelectorAll('.bc-template-skeleton')).toHaveLength(3)
  expect(screen.getByText(/Loading approved WhatsApp templates/)).toBeTruthy()
  expect(screen.queryByText('No approved templates yet')).toBeNull()

  await act(async () => {
    resolveOptions({ data: { templates: [], tags: [] } })
  })

  expect(screen.getByText('No approved templates yet')).toBeTruthy()
})

test('previews unlisted pasted numbers and asks for opt-in confirmation', async () => {
  api.get.mockResolvedValue({
    data: {
      templates: [{
        id: 1,
        name: 'approved_notice',
        status: 'APPROVED',
        category: 'UTILITY',
        language: 'en_US',
        body_text: 'A test notice',
      }],
      tags: [],
    },
  })
  api.post.mockResolvedValue({
    data: {
      count: 1,
      existing_contacts: 0,
      new_contacts: 1,
      import_summary: {
        total_rows: 2,
        valid: 1,
        invalid: 0,
        duplicates: 1,
        empty: 0,
        invalid_examples: [],
        rejected_count: 1,
      },
      sample: [{ id: null, name: null, phone: '+15005550007' }],
    },
  })

  render(<BroadcastWizardPage />)

  fireEvent.click(await screen.findByRole('button', { name: /approved_notice/ }))
  fireEvent.click(screen.getAllByRole('button', { name: /Continue/ })[0])
  fireEvent.change(screen.getByLabelText('Audience source'), { target: { value: 'csv' } })
  fireEvent.change(screen.getByLabelText('Phone numbers'), { target: { value: '15005550007' } })
  fireEvent.click(screen.getByRole('button', { name: 'Check audience' }))

  expect(await screen.findByText('1 recipient ready')).toBeTruthy()
  expect(screen.getByText('Import validation')).toBeTruthy()
  expect(screen.getByText(/Duplicates/)).toBeTruthy()
  expect(screen.getByRole('button', { name: /Download rejected rows/ })).toBeTruthy()
  expect(screen.getByRole('checkbox')).toBeTruthy()
})
