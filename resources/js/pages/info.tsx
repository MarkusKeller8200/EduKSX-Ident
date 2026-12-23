import { Link } from '@inertiajs/react';
import Layout from '@/components/layout';
import { PageBand } from '@/components/page-layout';
import { FOCUS_RING } from '@/lib/focus';

type Section = { title: string; text: string[]; list: string[]; links: { label: string; href: string }[] };

export default function Info({ page }: { page: { title: string; lead: string; sections: Section[] } }) {
    return (
        <Layout title={page.title}>
            <PageBand title={page.title}>{page.lead}</PageBand>
            <div className="flex max-w-3xl flex-col gap-8">
                {page.sections.map((section) => (
                    <section key={section.title} className="flex flex-col gap-3">
                        <h2 className="text-lg font-semibold">{section.title}</h2>
                        {section.text.map((text) => (
                            <p key={text}>{text}</p>
                        ))}
                        {section.list.length > 0 ? (
                            <ul className="flex list-disc flex-col gap-1.5 pl-5">
                                {section.list.map((text) => (
                                    <li key={text}>{text}</li>
                                ))}
                            </ul>
                        ) : null}
                        {section.links.length > 0 ? (
                            <ul className="flex flex-col gap-1.5">
                                {section.links.map((link) => (
                                    <li key={link.href}>
                                        {link.href.startsWith('/portal') ? (
                                            <Link href={link.href} className={`underline underline-offset-4 ${FOCUS_RING}`}>
                                                {link.label}
                                            </Link>
                                        ) : (
                                            <a href={link.href} className={`wrap-anywhere underline underline-offset-4 ${FOCUS_RING}`} rel="noreferrer">
                                                {link.label}
                                            </a>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        ) : null}
                    </section>
                ))}
            </div>
        </Layout>
    );
}
