/** Écran 2 — Confirmation et carte clé de suivi. */
export default function Confirmation({ trackingKey = "" }) {
  return (
    <main className="min-h-screen bg-page text-ink px-4 py-6">
      <h1>Dépôt enregistré</h1>
      <p>Gardez cette clé. Elle sert à suivre votre dossier.</p>
      <section className="rounded-card border-2 border-brand bg-card p-4">
        <p className="text-xs font-bold text-muted">Clé de suivi</p>
        <p className="font-mono text-2xl font-bold">{trackingKey}</p>
        <button type="button" className="min-h-touch">Copier la clé</button>
        <button type="button" className="min-h-touch">Télécharger le récépissé</button>
        <button type="button" className="min-h-touch">Accéder au suivi</button>
      </section>
      <button type="button">Nouveau dépôt</button>
    </main>
  );
}
