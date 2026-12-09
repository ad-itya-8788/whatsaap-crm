import { Head, Link } from '@inertiajs/react'
import ApiKeysPanel from '../components/settings/ApiKeysPanel.jsx'
import Icon from '../components/common/Icon.jsx'
import { useAuth } from '../context/AuthContext.jsx'
import { hasPermission } from '../lib/moduleAccess.js'
import { useSearchParams } from '../lib/navigation.js'

// Integration Guide ko Settings menu ke bina poori width mein kholta hai.
export default function ApiIntegrationPage() {
  const { user } = useAuth()
  const [params] = useSearchParams()

  return (
    <div className="settings-page api-integration-page">
      <Head title="API Integration Guide" />
      <div className="settings-main">
        <Link className="button button-sm button-ghost api-workbench-back" href="/settings?tab=api">
          <Icon name="back" size={16} /> Back to API settings
        </Link>
        <Link className="button button-sm button-secondary api-enquiry-shortcut" href="/settings/admin-enquiry-form">
          <Icon name="inbox" size={15} /> Test Enquiry Form
        </Link>
        <ApiKeysPanel guideOnly initialKeyId={params.get('key') || ''} canManage={user?.role === 'owner'}
          canTest={hasPermission(user, 'settings', 'manage')} canEditMedia={hasPermission(user, 'templates', 'edit')}
          canRotateKey={hasPermission(user, 'settings', 'edit')} />
      </div>
    </div>
  )
}
