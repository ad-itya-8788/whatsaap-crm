import { hasPermission } from '../lib/moduleAccess.js'
import { useCallback, useEffect, useState } from 'react'
import api, { getCachedApiResponse } from '../api/client.js'
import AiConfigPanel from '../components/ai/AiConfigPanel.jsx'
import AiKnowledgePanel from '../components/ai/AiKnowledgePanel.jsx'
import AiPlayground from '../components/ai/AiPlayground.jsx'
import AiUsagePanel from '../components/ai/AiUsagePanel.jsx'
import Icon from '../components/common/Icon.jsx'
import { useToast } from '../components/common/ToastProvider.jsx'
import { useAuth } from '../context/AuthContext.jsx'
import { errorMessage } from '../lib/utils.js'

const TABS = [
  { id: 'playground', label: 'Playground', icon: 'bot' },
  { id: 'setup', label: 'Setup', icon: 'settings' },
  { id: 'knowledge', label: 'Knowledge', icon: 'document' },
  { id: 'usage', label: 'Usage', icon: 'chart' },
]

function AgentsTabLoader() {
  return (
    <div className="loading-state loading-state--violet" role="status" aria-label="Loading AI agents">
      <span className="loading-state__ring"><Icon name="bot" /></span>
      <span className="loading-state__title">Loading AI Agents</span>
      <span className="loading-state__message">Preparing your AI assistant settings.</span>
    </div>
  )
}

export default function AgentsPage() {
  const { user } = useAuth()
  const toast = useToast()
  const cachedConfig = getCachedApiResponse('/api/app/ai/config')
  const [config, setConfig] = useState(() => cachedConfig?.data ?? { configured: false, provider: 'openai', model: 'gpt-4o-mini', base_url: '', api_key: '', embeddings_api_key: '', system_prompt: '', is_active: false })
  const [tab, setTab] = useState(() => cachedConfig && !cachedConfig.data?.configured ? 'setup' : 'playground')
  const [loading, setLoading] = useState(() => !cachedConfig)
  const canManage = user?.role === 'owner' && hasPermission(user, 'ai_agents', 'edit')

  const load = useCallback(async (signal) => {
    try {
      const { data } = await api.get('/api/app/ai/config', { signal })
      if (!signal?.aborted) setConfig(data)
      return data
    } catch (error) {
      if (!signal?.aborted && error.code !== 'ERR_CANCELED') {
        toast.error(errorMessage(error, 'Unable to load AI configuration.'))
      }
      return null
    } finally {
      if (!signal?.aborted) setLoading(false)
    }
  }, [toast])

  useEffect(() => {
    const controller = new AbortController()
    load(controller.signal).then((data) => {
      if (!controller.signal.aborted && data && !data.configured) {
        setTab((current) => current === 'playground' ? 'setup' : current)
      }
    })
    return () => controller.abort()
  }, [load])

  return (
    <div className="agents-page">
      <div className="agents-hero">
        <div className="agents-hero-icon"><Icon name="bot" size={24} /></div>
        <div>
          <h1>AI Agents</h1>
          <p>Configure the assistant, test answers, and manage its knowledge. Drafts are never auto-sent to customers.</p>
        </div>
        <span className={`agents-pill${config.configured && config.is_active ? ' is-ready' : ''}`}>
          {loading ? 'Checking AI status…' : config.configured && config.is_active ? 'AI enabled' : 'AI not ready'}
        </span>
      </div>

      <div className="agents-tabs" role="tablist">
        {TABS.map((item) => (
          <button type="button" role="tab" aria-selected={tab === item.id} key={item.id} className={`agents-tab${tab === item.id ? ' is-active' : ''}`} onClick={() => setTab(item.id)}>
            <Icon name={item.icon} size={16} /> {item.label}
          </button>
        ))}
      </div>

      <div className="agents-tab-content">
        {loading && (tab === 'playground' || tab === 'setup') ? (
          <AgentsTabLoader />
        ) : null}
        {!loading && tab === 'playground' && <AiPlayground configured={Boolean(config.configured && config.is_active)} />}
        {!loading && tab === 'setup' && <AiConfigPanel config={config} onSaved={load} canManage={canManage} />}
        {tab === 'knowledge' && <AiKnowledgePanel />}
        {tab === 'usage' && <AiUsagePanel />}
      </div>
    </div>
  )
}
