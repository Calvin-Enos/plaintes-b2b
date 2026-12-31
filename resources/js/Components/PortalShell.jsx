import { SkipLink } from './ui';

export default function PortalShell({ portal, eyebrow, children, ethics = false }) {
    const brand = portal?.brandPrimary || 'var(--brand-primary)';

    return (
        <div className="min-h-screen bg-page text-ink" style={{ '--brand-primary': brand }}>
            <SkipLink />
            <header className={`border-b border-line ${ethics ? 'bg-ethics text-white' : 'bg-card'}`}>
                <div className="mx-auto flex max-w-3xl items-start justify-between gap-3 px-4 py-4">
                    <div>
                        <p className={`text-xs font-semibold uppercase tracking-wide ${ethics ? 'text-white/80' : 'text-muted'}`}>
                            {eyebrow}
                        </p>
                        <p className="text-lg font-semibold">{portal?.displayName || 'Portail de dépôt'}</p>
                    </div>
                    <p className={`text-right text-sm ${ethics ? 'text-white/85' : 'text-muted'}`}>
                        Sans compte
                        <br />
                        moins de 3 minutes
                    </p>
                </div>
            </header>
            <main id="contenu" className="mx-auto max-w-3xl px-4 py-6">
                {children}
            </main>
            <footer className="mx-auto max-w-3xl px-4 pb-8 text-sm text-muted">
                Ce portail traite votre demande uniquement auprès de {portal?.displayName || "l'entreprise"}.
                Aucun autre canal n'est proposé ici.
            </footer>
        </div>
    );
}
