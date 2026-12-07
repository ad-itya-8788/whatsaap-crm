import PublicLayout from './PublicLayout.jsx'
import { CRMPreview, FeatureCards, GetStarted, ProductArt, TrustStrip } from './PublicProduct.jsx'

export function FeaturesPage() {
  return <PublicLayout title="Features" description="Explore the WhatsApp inbox, broadcasts, templates and reporting in Aayojan AI Ping.">
    <section className="public-home-hero public-home-hero--small">
      <div><h1>Manage WhatsApp with your whole team.</h1><p>From the first customer message to your next campaign, keep the work in a shared workspace.</p></div>
      <ProductArt priority />
    </section>
    <FeatureCards />
    <section className="public-split public-section"><div><h2>See the team inbox in action</h2><p>Handle incoming questions and follow the delivery status of your replies.</p></div><CRMPreview /></section>
    <TrustStrip />
    <GetStarted />
  </PublicLayout>
}
