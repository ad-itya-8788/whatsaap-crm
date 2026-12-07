import { ArrowUpRight, Mail, MapPin, Phone } from 'lucide-react'
import PublicLayout from './PublicLayout.jsx'
import PublicOfficeAddress from './PublicOfficeAddress.jsx'

export function ContactUsPage() {
  return <PublicLayout title="Contact Us" description="Contact the Aayojan AI team about Ping.">
    <header className="public-page-heading"><h1>Contact us</h1><p>Get in touch with the Aayojan AI team about Ping.</p></header>
    <div className="public-contact-grid">
      {[
        [Mail, 'Email', 'info@aayojanai.com', 'mailto:info@aayojanai.com'],
        [Phone, 'Phone', '+91 73784 32525', 'tel:+917378432525'],
      ].map(([Icon, title, value, href]) => <a className="public-feature public-contact-card" href={href} key={href}>
        <span className="public-icon"><Icon size={22} /></span>
        <h2>{title}</h2><span>{value} <ArrowUpRight size={16} /></span>
      </a>)}
      <section className="public-feature public-contact-card">
        <span className="public-icon"><MapPin size={22} /></span>
        <h2>Office address</h2>
        <PublicOfficeAddress />
      </section>
    </div>
  </PublicLayout>
}
