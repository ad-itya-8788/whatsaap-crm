// @vitest-environment jsdom
import { act, cleanup, render, screen, within } from '@testing-library/react'
import { afterEach, expect, it, vi } from 'vitest'
import api from '../api/client.js'
import SettingsPage from './SettingsPage.jsx'

const session = vi.hoisted(() => ({ user: null }))
vi.mock('@inertiajs/react', () => ({
  Link: ({ prefetch, onStart, onFinish, ...props }) => <a {...props} />,
  router: { visit: vi.fn() },
}))
vi.mock('../lib/navigation.js', () => ({ useSearchParams: () => [new URLSearchParams()] }))
vi.mock('../context/AuthContext.jsx', () => ({ useAuth: () => session }))
vi.mock('../components/common/ToastProvider.jsx', () => ({ useToast: () => ({}) }))
vi.mock('../lib/whatsappConfig.js', () => ({ useWhatsappConfig: () => ({ data: { status: 'connected' } }) }))
vi.mock('../api/client.js', () => ({
  default: { get: vi.fn() },
  getCachedApiResponse: vi.fn(() => null),
}))

afterEach(() => {
  cleanup()
  vi.clearAllMocks()
})

it('shows real identity, API totals, and working links for an owner', async () => {
  session.user = { id: 1, name: 'Workspace Owner', email: 'owner@example.test', role: 'owner' }
  api.get.mockImplementation(async (url) => {
    if (url.includes('/users')) return { data: { total: 42, data: [{ id: 1 }] } }
    if (url.includes('/tags')) throw new Error('Offline')
    return { data: [] }
  })
  render(<SettingsPage />)

  expect(screen.getByText('Workspace Owner')).toBeTruthy()
  expect(screen.getByText('owner@example.test')).toBeTruthy()
  expect(await screen.findByText('42')).toBeTruthy()
  expect(screen.getByTitle('Count unavailable').textContent).toBe('—')
  expect(screen.getByRole('link', { name: 'Open connection settings' }).getAttribute('href')).toBe('/settings?tab=whatsapp')
  const actions = screen.getByRole('region', { name: 'Quick actions' })
  expect(within(actions).getByRole('link', { name: /Message Templates/ }).getAttribute('href')).toBe('/templates')
  expect(screen.getByRole('heading', { name: 'WhatsApp connected' })).toBeTruthy()
})

it('shows colored count animations until workspace statistics arrive', async () => {
  session.user = { id: 1, name: 'Workspace Owner', role: 'owner' }
  const pendingRequests = []
  api.get.mockImplementation(() => new Promise((resolve) => pendingRequests.push(resolve)))
  render(<SettingsPage />)

  const loaders = screen.getAllByRole('status', { name: 'Loading count' })
  expect(loaders).toHaveLength(3)
  expect(loaders[0].classList.contains('tone-blue')).toBe(true)
  expect(loaders[1].classList.contains('tone-purple')).toBe(true)
  expect(loaders[2].classList.contains('tone-amber')).toBe(true)

  await act(async () => {
    pendingRequests.forEach((resolve) => resolve({ data: { total: 3, data: [] } }))
  })

  expect(screen.queryAllByRole('status', { name: 'Loading count' })).toHaveLength(0)
})

it('omits owner-only and unauthorized links and avoids their API requests', () => {
  session.user = { id: 2, name: 'Settings Member', role: 'agent', module_access: ['settings'] }
  render(<SettingsPage />)

  expect(screen.queryByRole('link', { name: 'API keys' })).toBeNull()
  expect(screen.queryByRole('link', { name: /Team members/i })).toBeNull()
  expect(screen.queryByRole('link', { name: /Templates/i })).toBeNull()
  expect(screen.getByRole('link', { name: /Manage WhatsApp/ })).toBeTruthy()
  expect(api.get).not.toHaveBeenCalled()
})
