export function hasPermission(user, module, action = 'view') {
  if (!user || !module) return false
  if (user.permissions) return user.permissions[module]?.includes(action) ?? false
  return action === 'view' && (user.module_access?.includes(module) ?? false)
}

export function hasModuleAccess(user, module) {
  return hasPermission(user, module)
}

export function moduleForPath(user, url) {
  const path = url.split('?')[0]
  return Object.entries(user?.modules ?? {}).find(([, module]) =>
    path === module.path || path.startsWith(module.path + '/')
  )?.[0]
}

export function hasReadOnlyInbox(user) {
  const actions = user?.permissions?.inbox
  return actions?.length === 1 && actions[0] === 'view'
}
