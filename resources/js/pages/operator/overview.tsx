import Layout from '@/components/layout';
import Numbers from '@/components/numbers';
import { PageBand, PageSection } from '@/components/page-layout';

type Counts = Record<'organizations' | 'enabled' | 'without_admin' | 'first_admin' | 'manifests' | 'platform_requests' | 'operator_requests' | 'platform_reviews', number>;

export default function Overview({ counts, code }: { counts: Counts; code: string }) {
    return (
        <Layout title="Übersicht des Betriebs">
            <PageBand title="Übersicht des Betriebs">
                Offene Schritte der Plattform. Ihr Kürzel «{code}» steht bei jedem Schritt im Protokoll. In die Verwaltung einer Schule sehen Sie hier nicht hinein.
            </PageBand>
            <PageSection title="Zu tun" panel={false}>
                <Numbers
                    items={[
                        { label: 'Module mit neuen Berechtigungen', value: counts.manifests, href: '/portal/betrieb/module' },
                        { label: 'Anträge für Plattformrollen', value: counts.platform_requests, href: '/portal/betrieb/plattformrollen' },
                        { label: 'Anträge für Betreiberpersonen', value: counts.operator_requests, href: '/portal/betrieb/betreiberpersonen' },
                        { label: 'Plattformrollen bald zu überprüfen', value: counts.platform_reviews, href: '/portal/betrieb/plattformrollen' },
                        { label: 'Schulen ohne Admin-Person', value: counts.without_admin, href: '/portal/betrieb/schulen' },
                    ]}
                />
            </PageSection>
            <PageSection title="Bestand" panel={false}>
                <Numbers
                    items={[
                        { label: 'Schulen', value: counts.organizations, href: '/portal/betrieb/schulen' },
                        { label: 'Davon mit Portal', value: counts.enabled, href: '/portal/betrieb/schulen' },
                        { label: 'Offene Bestätigungen der ersten Admin-Person', value: counts.first_admin, href: '/portal/betrieb/schulen' },
                    ]}
                />
            </PageSection>
        </Layout>
    );
}
