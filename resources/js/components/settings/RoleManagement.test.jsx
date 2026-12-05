// @vitest-environment jsdom
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { expect, test, vi } from 'vitest'
import api from '../../api/client.js'
import RoleManagement from './RoleManagement.jsx'

vi.mock('../../api/client.js', () => ({ default: { post: vi.fn().mockResolvedValue({ data: { id: 10 } }) } }))
vi.mock('../common/ToastProvider.jsx', () => ({ useToast: () => ({ success: vi.fn() }) }))

test('the role matrix can create an Inbox viewer without granting write actions', async () => {
  render(<RoleManagement onSaved={vi.fn()} catalog={{
    can_create: true,
    can_manage: true,
    roles: [],
    modules: { inbox: { label: 'Inbox' } },
    definitions: [
      { id: 1, module_key: 'inbox', action_key: 'view' },
      { id: 2, module_key: 'inbox', action_key: 'edit' },
      { id: 3, module_key: 'inbox', action_key: 'send' },
    ],
  }} />)
  fireEvent.click(screen.getByRole('button', { name: 'Create role' }))
  fireEvent.change(screen.getByRole('textbox', { name: 'Role name' }), { target: { value: 'Observer' } })
  fireEvent.click(screen.getByRole('checkbox', { name: 'Inbox View' }))
  expect(screen.getByRole('checkbox', { name: 'Inbox Update' }).checked).toBe(false)
  expect(screen.getByRole('checkbox', { name: 'Inbox Send' }).checked).toBe(false)
  fireEvent.click(screen.getByRole('button', { name: 'Save permissions' }))
  await waitFor(() => expect(api.post).toHaveBeenCalledWith('/api/app/roles', { name: 'Observer', permission_ids: [1] }))
})
