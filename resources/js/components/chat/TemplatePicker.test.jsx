// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, expect, it, vi } from 'vitest'
import api from '../../api/client.js'
import TemplatePicker from './TemplatePicker.jsx'

vi.mock('../../api/client.js', () => ({ default: { get: vi.fn() } }))
afterEach(cleanup)

it('sends a template with a saved image without a new file and keeps variables and button values', async () => {
  const template = {
    id: 12,
    name: 'welcome_image',
    language: 'en_GB',
    status: 'APPROVED',
    header_type: 'IMAGE',
    header_media_configured: true,
    body_text: 'Hello {{1}}',
    buttons: [
      { type: 'URL', url: 'https://example.test/help' },
      { type: 'URL', url: 'https://example.test/orders/{{1}}' },
    ],
  }
  api.get.mockResolvedValue({ data: [template] })
  const onSend = vi.fn()
  render(<TemplatePicker open onClose={() => {}} onSend={onSend} />)

  fireEvent.click(await screen.findByRole('button', { name: /welcome_image/ }))
  expect(screen.getByText('The saved header will be used automatically.')).toBeTruthy()
  fireEvent.change(screen.getByLabelText('Body variable 1'), { target: { value: 'Asha' } })
  fireEvent.change(screen.getByLabelText('URL suffix 2'), { target: { value: '12345' } })
  fireEvent.click(screen.getByRole('button', { name: 'Send template' }))

  expect(onSend).toHaveBeenCalledWith(template, {
    body: ['Asha'],
    headerText: undefined,
    headerFile: null,
    buttonParams: { 1: '12345' },
  })
})
