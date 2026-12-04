// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, expect, it, vi } from 'vitest'
import MessageBubble from './MessageBubble.jsx'

vi.mock('../common/ToastProvider.jsx', () => ({ useToast: () => ({}) }))

afterEach(cleanup)

function showMessage(message) {
  return render(<MessageBubble incoming message={{ id: 12, created_at: '2026-01-01T10:00:00Z', ...message }} />)
}

it('renders WhatsApp stickers and GIF attachments inline', () => {
  const { rerender } = showMessage({ content_type: 'sticker', media_url: '123', filename: 'sticker.webp' })
  expect(screen.getByRole('img', { name: 'sticker.webp' }).getAttribute('src')).toMatch(/\/messages\/12\/media$/)

  rerender(<MessageBubble incoming message={{ id: 12, content_type: 'document', media_type: 'image/gif', media_url: '123', filename: 'animation.gif' }} />)
  expect(screen.getByRole('img', { name: 'animation.gif' })).toBeTruthy()
})

it('shows a clickable preview for a website URL without fetching its contents', () => {
  const { container } = showMessage({ content_text: 'See https://example.com/help.' })
  const preview = container.querySelector('.message-link-preview')
  expect(preview.getAttribute('href')).toBe('https://example.com/help')
  expect(container.querySelector('.message-link-preview img')).toBeNull()
})

it('renders a direct GIF link and keeps the link if the image fails', () => {
  const url = 'https://example.com/animation.gif?v=1'
  const { container } = showMessage({ content_text: url })
  const image = container.querySelector('.message-link-preview img')
  expect(image.getAttribute('src')).toBe(url)
  fireEvent.error(image)
  expect(container.querySelector('.message-link-preview img')).toBeNull()
  expect(container.querySelector('.message-link-preview').getAttribute('href')).toBe(url)
})
