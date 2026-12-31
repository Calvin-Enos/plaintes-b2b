/** Écran 4 — Back-office SAV, fiche dossier 2 colonnes. */
export default function Sav() {
  return (
    <main className="min-h-screen bg-page text-ink p-6">
      <h1>Back-office SAV</h1>
      <div className="grid gap-4 md:grid-cols-2">
        <section>
          <h2>File des dossiers</h2>
          <p>Filtres : Tous · SLA proche · SLA dépassé · Contestées</p>
        </section>
        <section>
          <h2>Faits et preuves</h2>
          <p>Badge d'urgence · SLA interne · Modèles de réponse · Historique</p>
          <p>Transcription de la note vocale : prévue en V2</p>
        </section>
      </div>
    </main>
  );
}
