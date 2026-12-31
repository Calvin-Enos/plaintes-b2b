/** Écran 5 — Espace Éthique et conformité. Bandeau sombre verrouillé. */
export default function Espace() {
  return (
    <main className="min-h-screen bg-page text-ink">
      <header className="bg-ethics px-4 py-3 text-white">
        <h1>Espace Éthique, dossier confidentiel</h1>
        <p>Référent Éthique, 2FA validée</p>
      </header>
      <section className="p-6">
        <p>Lanceur d'alerte anonyme</p>
        <p>Aucune identité, aucune adresse IP, métadonnées retirées</p>
        <h2>Journal d'audit chaîné SHA-256</h2>
        <button type="button">Export PDF horodaté</button>
      </section>
    </main>
  );
}
