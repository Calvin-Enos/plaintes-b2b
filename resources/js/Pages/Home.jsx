export default function Home() {
    return (
        <main className="min-h-screen bg-page text-ink px-4 py-10">
            <h1 className="text-2xl font-semibold">Plateforme B2B plaintes et alertes éthiques</h1>
            <p className="mt-3 text-muted">
                MVP local — squelette Laravel 12, Inertia, React et PostgreSQL 16.
            </p>
            <p className="mt-6">
                Portail de démonstration :{' '}
                <a className="text-brand underline" href="/p/gaz-cotonou">
                    /p/gaz-cotonou
                </a>
            </p>
            <p className="mt-2">
                <a className="text-brand underline" href="/login">
                    Connexion back-office
                </a>
            </p>
        </main>
    );
}
