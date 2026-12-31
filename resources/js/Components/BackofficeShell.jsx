import { roleLabels } from '../lib/labels';
import { SkipLink } from './ui';

export default function BackofficeShell({ title, tenant, viewer, ethics = false, children }) {
    return (
        <div className="min-h-screen bg-page text-ink">
            <SkipLink />
            <header className={ethics ? 'bg-ethics text-white' : 'border-b border-line bg-card'}>
                <div className="mx-auto flex max-w-6xl flex-col gap-3 px-4 py-4 md:flex-row md:items-center md:justify-between">
                    <div>
                        <p className={`text-xs font-semibold uppercase tracking-wide ${ethics ? 'text-white/80' : 'text-muted'}`}>
                            {tenant?.displayName || 'Back-office'}
                        </p>
                        <h1 className="text-xl font-semibold">{title}</h1>
                    </div>
                    <div className={`text-sm ${ethics ? 'text-white/90' : 'text-muted'}`}>
                        <p className="font-medium">{viewer?.name}</p>
                        <p>{roleLabels[viewer?.role] || viewer?.role}</p>
                    </div>
                </div>
            </header>
            <main id="contenu" className="mx-auto max-w-6xl px-4 py-6">
                {children}
            </main>
            {!ethics ? (
                <p className="mx-auto max-w-6xl px-4 pb-8 text-sm text-muted">
                    Les délais affichés ici sont internes à l'entreprise.
                </p>
            ) : null}
        </div>
    );
}
