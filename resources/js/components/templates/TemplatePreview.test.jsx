// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, expect, it, vi } from 'vitest'
import TemplateCard from './TemplateCard.jsx'
import TemplatePreview from './TemplatePreview.jsx'
import TemplatePreviewModal from './TemplatePreviewModal.jsx'

afterEach(cleanup)

it('renders a saved image preview URL for an image template', () => {
  render(
    <TemplatePreview
      template={{
        header_type: 'IMAGE',
        header_preview_url: '/api/app/whatsapp/templates/12/preview',
        body_text: 'Welcome!',
      }}
    />,
  )

  expect(screen.getByRole('img', { name: 'Template image header' }).getAttribute('src'))
    .toBe('/api/app/whatsapp/templates/12/preview')
})

it('explains that an original image is needed when no preview is saved', () => {
  render(<TemplatePreview template={{ header_type: 'IMAGE', body_text: 'Welcome!' }} />)

  expect(screen.getByText('Upload original image to preview')).toBeTruthy()
})

it('renders WhatsApp formatting, date, and timestamp in the phone preview', () => {
  const { container } = render(
    <TemplatePreview
      template={{ body_text: 'Hello *Aayojan* _team_\nSecond line' }}
      phone
      businessName="Demo Business"
      timestamp="10:42 AM"
    />,
  )

  expect(container.querySelector('.preview-bubble strong')?.textContent).toBe('Aayojan')
  expect(container.querySelector('.preview-bubble em')?.textContent).toBe('team')
  expect(container.querySelectorAll('br')).toHaveLength(1)
  expect(screen.getByText('Demo Business')).toBeTruthy()
  expect(screen.getByText('TODAY')).toBeTruthy()
  expect(screen.getByText(/10:42 AM/)).toBeTruthy()
})

it('shows the distinct category badge color on template cards', () => {
  render(
    <TemplateCard
      template={{ id: 1, name: 'offer', category: 'MARKETING', language: 'en_US' }}
      statusLabel="Approved"
      statusTone="approved"
      canManage={false}
      hasContacts={false}
      busy=""
      isEditing={false}
      onPreview={() => {}}
      onSend={() => {}}
      onRevision={() => {}}
      onSubmit={() => {}}
      onEdit={() => {}}
      onDelete={() => {}}
    />,
  )

  expect(screen.getByText('MARKETING').className).toContain('badge-category-purple')
})

it('saves one public HTTPS source for a reusable video header', async () => {
  const onSave = vi.fn().mockResolvedValue(undefined)
  const template = { id: 12, name: 'welcome_video', status: 'APPROVED', header_type: 'VIDEO' }
  render(<TemplatePreviewModal template={template} canManage onClose={() => {}} onSaveHeaderMedia={onSave} />)

  fireEvent.click(screen.getByRole('button', { name: 'Save header media' }))
  expect(screen.getByRole('alert').textContent).toMatch(/choose one file or enter one/i)
  expect(onSave).not.toHaveBeenCalled()

  fireEvent.change(screen.getByLabelText('Or public HTTPS URL'), { target: { value: 'https://cdn.example.test/welcome.mp4' } })
  fireEvent.click(screen.getByRole('button', { name: 'Save header media' }))

  await waitFor(() => expect(onSave).toHaveBeenCalledWith(template, { url: 'https://cdn.example.test/welcome.mp4' }))
  expect((await screen.findByRole('status')).textContent).toBe('Header media saved.')
})

it('switches templates directly from the preview dropdown', () => {
  const first = { id: 1, name: 'welcome' }
  const second = { id: 2, name: 'offer' }
  const onSelect = vi.fn()
  render(
    <TemplatePreviewModal
      template={first}
      templates={[first, second]}
      activeId={first.id}
      onSelect={onSelect}
      onClose={() => {}}
    />,
  )

  fireEvent.change(screen.getByLabelText('Choose template'), { target: { value: '2' } })

  expect(onSelect).toHaveBeenCalledWith(second)
})
