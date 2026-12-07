// @vitest-environment jsdom
import { act, render, screen } from '@testing-library/react'
import { expect, test, vi } from 'vitest'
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
