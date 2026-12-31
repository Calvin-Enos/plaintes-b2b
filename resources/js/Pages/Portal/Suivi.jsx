/** Écran 3 — Suivi Plaignant, contestation avant clôture. Aucun recours externe. */
export default function Suivi({ contestationEnabled = true, trackingPinRequired = false, externalRecourse = false }) {
  return (
    <main className="min-h-screen bg-page text-ink px-4 py-6">
      <h1>Suivi de votre dossier</h1>
      <ol>
        <li>Reçue</li>
        <li>En cours de traitement</li>
        <li>Réponse de l'entreprise</li>
        <li>Réexamen interne</li>
        <li>Résolue</li>
      </ol>
      <p>Conseil · recommandations internes uniquement.</p>
      {contestationEnabled ? (
        <div>
          <button type="button" className="min-h-touch">Confirmer la résolution</button>
          <button type="button" className="min-h-touch">Contester la réponse</button>
        </div>
      ) : null}
      {trackingPinRequired ? <p>PIN de suivi demandé.</p> : null}
      {externalRecourse ? <p>Recours externe</p> : null}
    </main>
  );
}
