import { PublicLogo } from './PublicHeader.jsx'
import { LoaderCircle } from 'lucide-react'
import PublicLayout from '../public/PublicLayout.jsx'
import { CRMPreview, FeatureCards, HeroCopy, laptop, ProductArt, TrustStrip } from '../public/PublicProduct.jsx'

export function PublicAuthCard({ title, subtitle, children, footer, artwork = false, heading = 'h1' }) {
  const Heading = heading
  return <section className="public-auth-card" aria-labelledby="public-auth-title">
    <PublicLogo />
    {artwork && <ProductArt src={laptop} className="public-laptop" priority />}
    <Heading id="public-auth-title">{title}</Heading>
    {subtitle && <p>{subtitle}</p>}
    {children}
    {footer && <div className="public-auth-footer">{footer}</div>}
  </section>
}

export function PublicAuthLayout({ title, subtitle, children, footer, setup = false }) {
  return <PublicLayout title={title} setup={setup}>
    <div className="public-auth-split public-auth-split--simple">
      <div className="public-auth-promo"><ProductArt priority /></div>
      <PublicAuthCard title={title} subtitle={subtitle} footer={footer}>{children}</PublicAuthCard>
    </div>
  </PublicLayout>
}

export default function LoginExperience({ title, subtitle, children, footer, progress }) {
  return <PublicLayout title="Sign In">
    <div className="public-auth-split">
      <div className="public-auth-promo">
        <div className="public-login-hero"><HeroCopy heading="h2" /><ProductArt priority /></div>
        <FeatureCards compact />
        <CRMPreview />
      </div>
      <PublicAuthCard title={title} subtitle={subtitle} footer={footer} artwork>{children}</PublicAuthCard>
    </div>
    <TrustStrip />
    {progress && <div className="public-login-progress">
      <div className="public-login-progress-card" role="status" aria-live="polite" aria-atomic="true">
        <PublicLogo />
        <LoaderCircle className="public-spinner" size={34} aria-hidden="true" />
        <strong>{progress}</strong>
      </div>
    </div>}
  </PublicLayout>
}
