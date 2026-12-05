import DeveloperAttribution from '../../components/common/DeveloperAttribution.jsx'
import { useBranding } from '../../lib/branding.js'

export default function Footer() {
  const brand = useBranding()

  return (
    <footer className="sa-footer">
      <span className="sa-footer__copy">
        © {new Date().getFullYear()} {brand.name} · Super Admin console
      </span>
      <span className="sa-footer__readonly">Read-only</span>
      <DeveloperAttribution className="sa-footer__credit" compact />
    </footer>
  )
}
