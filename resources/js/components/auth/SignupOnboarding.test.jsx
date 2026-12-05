// @vitest-environment jsdom
import { render, screen } from '@testing-library/react'
import { expect, test, vi } from 'vitest'
import { WhatsAppOnboardingPage } from './SignupOnboarding.jsx'

vi.mock('@inertiajs/react', () => ({ Link: 'a' }))
vi.mock('../../api/client.js', () => ({
  default: { post: vi.fn() },
  csrf: vi.fn(),
}))
vi.mock('../../context/AuthContext.jsx', () => ({ useAuth: () => ({ logout: vi.fn() }) }))
vi.mock('../common/DeveloperAttribution.jsx', () => ({ default: () => null }))

test('WhatsApp onboarding offers a light setup path without Facebook signup UI', () => {
  render(<WhatsAppOnboardingPage connection={null} />)

  expect(screen.getByRole('main').className).toContain('whatsapp-onboarding-page')
  expect(screen.queryByText(/facebook/i)).toBeNull()
  expect(screen.getByRole('button', { name: 'Continue to workspace' })).toBeTruthy()
  expect(screen.getByRole('link', { name: 'WhatsApp settings' }).getAttribute('href')).toBe('/settings?tab=whatsapp')
})

test('connected WhatsApp onboarding provides a direct dashboard link', () => {
  render(<WhatsAppOnboardingPage connection={{ status: 'connected', verified_name: 'Example Business' }} />)

  expect(screen.getByText('Example Business')).toBeTruthy()
  expect(screen.getByRole('link', { name: 'Open dashboard' }).getAttribute('href')).toBe('/dashboard')
})
