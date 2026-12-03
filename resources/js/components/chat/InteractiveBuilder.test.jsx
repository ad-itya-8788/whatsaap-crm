// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, expect, it, vi } from 'vitest'
import InteractiveBuilder from './InteractiveBuilder.jsx'

afterEach(cleanup)

it('explains missing choices and sends a button message with generated IDs', () => {
  const onSend = vi.fn()
  render(<InteractiveBuilder open onClose={() => {}} onSend={onSend} />)

  fireEvent.click(screen.getByRole('button', { name: 'Send interactive message' }))
  expect(screen.getByRole('alert').textContent).toBe('Write the message customers will see.')
  expect(onSend).not.toHaveBeenCalled()

  fireEvent.change(screen.getByLabelText(/Message text/), { target: { value: 'How can we help?' } })
  fireEvent.click(screen.getByRole('button', { name: 'Send interactive message' }))
  expect(screen.getByRole('alert').textContent).toBe('Add a label for choice 1.')
  expect(onSend).not.toHaveBeenCalled()

  fireEvent.change(screen.getByLabelText('Choice 1'), { target: { value: 'Pricing' } })
  fireEvent.change(screen.getByLabelText('Choice 2'), { target: { value: 'Support' } })
  fireEvent.click(screen.getByRole('button', { name: 'Send interactive message' }))

  expect(onSend).toHaveBeenCalledWith(expect.objectContaining({
    kind: 'buttons',
    body: 'How can we help?',
    buttons: [
      { id: 'option_1', title: 'Pricing' },
      { id: 'option_2', title: 'Support' },
    ],
  }))
})

it('keeps the message text when switching between buttons and list', () => {
  render(<InteractiveBuilder open onClose={() => {}} onSend={() => {}} />)

  fireEvent.change(screen.getByLabelText(/Message text/), { target: { value: 'Choose a service' } })
  fireEvent.click(screen.getByRole('button', { name: /List/ }))

  expect(screen.getByLabelText(/Message text/).value).toBe('Choose a service')
  expect(screen.queryByPlaceholderText('Reply ID')).toBeNull()
  expect(screen.getByPlaceholderText(/Choose an option/)).toBeTruthy()
})
