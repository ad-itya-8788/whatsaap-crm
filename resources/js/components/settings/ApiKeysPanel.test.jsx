// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, expect, it, vi } from 'vitest'
import api from '../../api/client.js'
import { ToastProvider } from '../common/ToastProvider.jsx'
import ApiKeysPanel, { buildCurlExample, buildFetchExample } from './ApiKeysPanel.jsx'

vi.mock('../../api/client.js', () => ({
  default: { get: vi.fn(), post: vi.fn(), patch: vi.fn(), delete: vi.fn() },
  getCachedApiResponse: vi.fn(() => null),
}))

afterEach(() => {
  cleanup()
  vi.clearAllMocks()
  vi.unstubAllEnvs()
})

it('adds the enquiry scope to an existing key and keeps its current scope', async () => {
  const key = { id: 1, name: 'School CRM', scopes: ['messages:send'], is_active: true }
  const scopes = ['messages:send', 'enquiries:send']
  api.get.mockResolvedValue({ data: { data: [key], scopes } })
  api.patch.mockResolvedValue({ data: { data: { ...key, scopes } } })

  render(<ToastProvider><ApiKeysPanel canManage /></ToastProvider>)
  fireEvent.click(await screen.findByRole('button', { name: 'Edit' }))
  const editor = within(screen.getByRole('heading', { name: 'Edit API key' }).closest('form'))
  expect(editor.getByRole('checkbox', { name: 'Send messages' }).checked).toBe(true)
  fireEvent.click(editor.getByRole('checkbox', { name: 'Send enquiries' }))
  fireEvent.click(editor.getByRole('button', { name: 'Save changes' }))

  await waitFor(() => expect(api.patch).toHaveBeenCalledWith('/api/app/api-keys/1', {
    name: key.name, is_active: true, scopes,
  }))
  expect(await screen.findByText('Send messages, Send enquiries')).toBeTruthy()
})

it('generates integration examples from configured enquiry types only', () => {
  vi.stubEnv('VITE_API_BASE_URL', 'https://api.example.test/')
  const mappings = [{ enquiry_type: 'admission', is_active: true }]
  const curl = buildCurlExample(mappings)
  const fetchExample = buildFetchExample(mappings)

  expect(curl).toContain('https://api.example.test/api/v1/enquiries')
  expect(curl).toContain('wacrm_live_REPLACE_WITH_YOUR_KEY')
  expect(curl).toContain('"enquiry_type": "admission"')
  expect(curl).not.toContain('"name"')
  expect(curl).not.toContain('"branch"')
  expect(curl).not.toContain('"course"')
  expect(curl).not.toContain('"variables"')
  expect(fetchExample).toContain("fetch('https://api.example.test/api/v1/enquiries'")
  expect(fetchExample).toContain("method: 'POST'")
  expect(fetchExample).toContain('"enquiry_type": "admission"')
  expect(fetchExample).not.toContain('"name"')
  expect(fetchExample).not.toContain('"branch"')
  expect(fetchExample).not.toContain('"course"')
  expect(fetchExample).not.toContain('"variables"')
})

it('loads mappings when the template mapping tab is opened', async () => {
  api.get.mockImplementation((url) => {
    if (url === '/api/app/api-keys') {
      return Promise.resolve({ data: {
        data: [{ id: 1, name: 'School CRM', key_prefix: 'wacrm_live_abc', scopes: ['enquiries:send'], is_active: true }],
        scopes: ['enquiries:send'],
      } })
    }
    if (url === '/api/app/api-keys/options') {
      return Promise.resolve({ data: { data: { templates: [], senders: [] } } })
    }
    if (url === '/api/app/api-keys/1/mappings') {
      return Promise.resolve({ data: { data: [{ id: 3, enquiry_type: 'admission', template_name: 'admission_enquiry', template_language: 'en_US', whatsapp_config_id: 2, variable_map: ['name', 'branch'], is_active: true }] } })
    }
    return Promise.reject(new Error(`Unexpected URL: ${url}`))
  })
  api.patch.mockResolvedValue({ data: { data: { id: 3, enquiry_type: 'admission', template_name: 'admission_enquiry', template_language: 'en_US', whatsapp_config_id: 2, variable_map: ['name', 'branch'], is_active: false } } })

  render(<ToastProvider><ApiKeysPanel canManage /></ToastProvider>)
  const testLink = screen.getByRole('link', { name: 'Test API' })
  expect(testLink.getAttribute('href')).toBe('/settings/enquiry-test')
  expect(testLink.getAttribute('target')).toBe('_blank')
  fireEvent.click(await screen.findByRole('tab', { name: 'Template Mapping' }))

  expect(await screen.findByLabelText('Application / API key')).toBeTruthy()
  expect(await screen.findByText('admission')).toBeTruthy()
  expect(api.get).toHaveBeenCalledWith('/api/app/api-keys/1/mappings', expect.anything())

  fireEvent.click(screen.getByRole('button', { name: 'Disable' }))
  await waitFor(() => expect(api.patch).toHaveBeenCalledWith(
    '/api/app/api-keys/1/mappings/3',
    expect.objectContaining({ is_active: false }),
  ))
})

function mockMappingOptions(templates) {
  const responses = {
    '/api/app/api-keys': { data: [{ id: 1, name: 'School CRM', scopes: ['enquiries:send'], is_active: true }], scopes: ['enquiries:send'] },
    '/api/app/api-keys/options': { data: { templates, senders: [{ id: 2, label: 'School sender' }] } },
    '/api/app/api-keys/1/mappings': { data: [] },
  }
  api.get.mockImplementation(async (url) => ({ data: responses[url] }))
}

it('previews distinct header and body samples and saves only detected request field mappings', async () => {
  mockMappingOptions([
    {
      id: 5, name: 'positional', language: 'en_US', header_type: 'TEXT', header_content: 'Campus {{1}}', body_text: 'Hello {{1}}',
      required_variables: [{ key: 'header.1', component: 'header', name: '1' }, { key: 'body.1', component: 'body', name: '1' }],
    },
    {
      id: 7, name: 'named', language: 'en_GB', body_text: 'Hello {{first_name}}. Course: {{course}}',
      required_variables: [{ key: 'body.first_name', component: 'body', name: 'first_name' }, { key: 'body.course', component: 'body', name: 'course' }],
    },
  ])
  api.post.mockResolvedValue({ data: { data: { id: 1, enquiry_type: 'admission', is_active: true, ready: false } } })

  render(<ToastProvider><ApiKeysPanel canManage /></ToastProvider>)
  fireEvent.click(screen.getByRole('tab', { name: 'Template Mapping' }))
  await screen.findByRole('option', { name: 'positional (en_US)' })
  const template = screen.getByLabelText('Approved template')
  fireEvent.change(template, { target: { value: '5' } })
  fireEvent.change(screen.getByLabelText('Header {{1}} request field'), { target: { value: 'branch' } })
  fireEvent.change(screen.getByLabelText('Body {{1}} request field'), { target: { value: 'name' } })

  const preview = within(screen.getByRole('region', { name: 'WhatsApp template preview' }))
  expect(preview.getByText('Campus City Campus')).toBeTruthy()
  expect(preview.getByText('Hello Avery Sharma')).toBeTruthy()
  expect(screen.getByText('Sample data')).toBeTruthy()
  expect(screen.queryByText('Image header')).toBeNull()

  fireEvent.change(template, { target: { value: '7' } })
  expect(screen.queryByLabelText('Header {{1}} request field')).toBeNull()
  fireEvent.change(screen.getByLabelText('Enquiry type'), { target: { value: 'admission' } })
  fireEvent.change(screen.getByLabelText('Sender number'), { target: { value: '2' } })
  fireEvent.change(screen.getByLabelText('Body {{first_name}} request field'), { target: { value: 'variables.first_name' } })
  expect(screen.getByText('Map body variable {{course}}.')).toBeTruthy()
  await waitFor(() => expect(screen.getByRole('button', { name: 'Add mapping' }).disabled).toBe(false))
  fireEvent.click(screen.getByRole('button', { name: 'Add mapping' }))

  await waitFor(() => expect(api.post).toHaveBeenCalledWith('/api/app/api-keys/1/mappings', {
    enquiry_type: 'admission', message_template_id: 7, whatsapp_config_id: 2, template_language: 'en_GB',
    variable_map: { 'body.first_name': 'variables.first_name', 'body.course': null }, is_active: true,
  }))
  expect(await screen.findByText('Needs setup')).toBeTruthy()
})

it('uses stored header files for preview and readiness and supports replacing and removing them', async () => {
  const url = '/api/app/whatsapp/templates/3/header-media'
  const previewUrl = '/api/app/whatsapp/templates/3/preview?stored=1'
  mockMappingOptions([{ id: 3, name: 'image_header', language: 'en_US', header_type: 'IMAGE', body_text: 'Hello!', header_media_stored: false }])
  api.post.mockImplementation(async (_url, payload) => ({ data: payload.remove ? { header_media_stored: false } : {
    header_media_stored: true, header_media_filename: payload.get('file').name, header_media_preview_url: previewUrl,
  } }))

  render(<ToastProvider><ApiKeysPanel canManage /></ToastProvider>)
  fireEvent.click(screen.getByRole('tab', { name: 'Template Mapping' }))
  await screen.findByRole('option', { name: 'image_header (en_US)' })
  fireEvent.change(screen.getByLabelText('Approved template'), { target: { value: '3' } })
  fireEvent.change(screen.getByLabelText('Enquiry type'), { target: { value: 'admission' } })
  fireEvent.change(screen.getByLabelText('Sender number'), { target: { value: '2' } })
  expect(screen.getByText('Upload an image header file.')).toBeTruthy()

  for (const name of ['brochure.png', 'brochure-update.png']) {
    const file = new File(['image'], name, { type: 'image/png' })
    fireEvent.change(screen.getByLabelText('Upload image header'), { target: { files: [file] } })
    expect(await screen.findByText(name)).toBeTruthy()
    expect(api.post.mock.lastCall[0]).toBe(url)
    expect(api.post.mock.lastCall[1].get('file')).toBe(file)
  }

  expect(screen.getByRole('link', { name: 'Preview' }).getAttribute('href')).toBe(previewUrl)
  expect(screen.getByRole('img', { name: 'Template image header' }).getAttribute('src')).toBe(previewUrl)
  expect(screen.getByText('Ready to send')).toBeTruthy()
  fireEvent.click(screen.getByRole('button', { name: 'Remove' }))
  fireEvent.click(screen.getByRole('button', { name: 'Remove file' }))

  await waitFor(() => expect(api.post).toHaveBeenLastCalledWith(url, { remove: true }))
  expect(await screen.findByText('Upload an image header file.')).toBeTruthy()
  expect(screen.queryByRole('link', { name: 'Preview' })).toBeNull()
})

it('marks unsupported template headers as incomplete without asking for media', async () => {
  mockMappingOptions([{ id: 8, name: 'unsupported_header', language: 'en_US', header_type: 'AUDIO', body_text: 'Hello!' }])

  render(<ToastProvider><ApiKeysPanel canManage /></ToastProvider>)
  fireEvent.click(screen.getByRole('tab', { name: 'Template Mapping' }))
  await screen.findByRole('option', { name: 'unsupported_header (en_US)' })
  fireEvent.change(screen.getByLabelText('Approved template'), { target: { value: '8' } })

  expect(screen.getByText('Choose a template with a supported header type.')).toBeTruthy()
  expect(screen.queryByLabelText(/Upload .* header/)).toBeNull()
})

it('shows request metadata in API logs', async () => {
  api.get.mockImplementation((url) => {
    if (url === '/api/app/api-keys') {
      return Promise.resolve({ data: {
        data: [{ id: 1, name: 'School CRM', key_prefix: 'wacrm_live_abc', scopes: ['enquiries:send'], is_active: true }],
        scopes: ['enquiries:send'],
      } })
    }
    if (url === '/api/app/api-keys/options') {
      return Promise.resolve({ data: { data: { templates: [], senders: [] } } })
    }
    if (url === '/api/app/api-keys/1/logs') {
      return Promise.resolve({ data: { data: [{
        id: 9,
        created_at: '2026-11-30T10:00:00.000000Z',
        request_method: 'POST',
        request_endpoint: '/api/v1/enquiries',
        http_status: 201,
        enquiry_id: 'ENQ1001',
        enquiry_type: 'admission',
        phone: '+919876543210',
        template_name: 'admission_enquiry',
        status: 'accepted',
        whatsapp_message_id: 'wamid.success',
        error_reason: null,
        error_code: null,
      }] } })
    }
    return Promise.reject(new Error(`Unexpected URL: ${url}`))
  })

  render(<ToastProvider><ApiKeysPanel canManage /></ToastProvider>)
  fireEvent.click(await screen.findByRole('tab', { name: 'API Logs' }))

  expect(await screen.findByText('/api/v1/enquiries')).toBeTruthy()
  expect(screen.getByRole('columnheader', { name: 'HTTP' })).toBeTruthy()
  expect(screen.getByText('201')).toBeTruthy()
  expect(screen.getByText('WhatsApp accepted the request; delivery is not confirmed.')).toBeTruthy()
  expect(screen.queryByText('No API requests yet.')).toBeNull()
})

it('shows the provider error code for privacy-safe delivery failures', async () => {
  api.get.mockImplementation((url) => {
    if (url === '/api/app/api-keys') {
      return Promise.resolve({ data: {
        data: [{ id: 1, name: 'School CRM', key_prefix: 'wacrm_live_abc', scopes: ['enquiries:send'], is_active: true }],
        scopes: ['enquiries:send'],
      } })
    }
    if (url === '/api/app/api-keys/options') return Promise.resolve({ data: { data: { templates: [], senders: [] } } })
    if (url === '/api/app/api-keys/1/logs') {
      return Promise.resolve({ data: { data: [{
        id: 10,
        created_at: '2026-12-01T10:00:00.000000Z',
        request_method: 'POST',
        request_endpoint: '/api/v1/enquiries',
        http_status: 201,
        enquiry_id: 'ENQ1002',
        enquiry_type: 'admission',
        template_name: 'admission_enquiry',
        status: 'failed',
        whatsapp_message_id: 'wamid.failed',
        error_reason: 'WhatsApp reported a delivery failure.',
        error_code: '131049',
      }] } })
    }
    return Promise.reject(new Error(`Unexpected URL: ${url}`))
  })

  render(<ToastProvider><ApiKeysPanel canManage /></ToastProvider>)
  fireEvent.click(await screen.findByRole('tab', { name: 'API Logs' }))

  expect(await screen.findByText('WhatsApp reported a delivery failure.')).toBeTruthy()
  expect(screen.getByText('Error code: 131049')).toBeTruthy()
})

it('shows a logs-only error with retry instead of the empty state', async () => {
  let attempts = 0
  api.get.mockImplementation((url) => {
    if (url === '/api/app/api-keys') {
      return Promise.resolve({ data: {
        data: [{ id: 1, name: 'School CRM', key_prefix: 'wacrm_live_abc', scopes: ['enquiries:send'], is_active: true }],
        scopes: ['enquiries:send'],
      } })
    }
    if (url === '/api/app/api-keys/options') {
      return Promise.resolve({ data: { data: { templates: [], senders: [] } } })
    }
    if (url === '/api/app/api-keys/1/logs') {
      attempts += 1
      if (attempts === 1) {
        return Promise.reject({ response: { data: { error: { message: 'Unable to read API logs.' } } } })
      }
      return Promise.resolve({ data: { data: [] } })
    }
    return Promise.reject(new Error(`Unexpected URL: ${url}`))
  })

  render(<ToastProvider><ApiKeysPanel canManage /></ToastProvider>)
  fireEvent.click(await screen.findByRole('tab', { name: 'API Logs' }))

  expect(await screen.findByText('Unable to read API logs.')).toBeTruthy()
  expect(screen.queryByText('No API requests yet.')).toBeNull()

  fireEvent.click(screen.getByRole('button', { name: 'Try again' }))
  expect(await screen.findByText('No API requests yet.')).toBeTruthy()
  expect(screen.queryByText('Unable to read API logs.')).toBeNull()
})
