import { formOrderV1 } from "../../design-tokens";

/** Écran 1 — Portail Plaignant mobile. Ordre du formulaire aligné sur la maquette V1. */
export default function Depot({ slug, formOrder = null }) {
  const order = formOrder ?? Object.fromEntries(formOrderV1.map((s) => [s.step, s.fields]));

  return (
    <main className="min-h-screen bg-page text-ink">
      <header className="flex items-center justify-between px-4 py-3">
        <p className="font-semibold">Portail de dépôt</p>
        <p className="text-sm text-muted">Sans compte, moins de 3 minutes</p>
      </header>
      <ol className="grid gap-4 px-4">
        <li>
          <h1>Étape 1 sur 4 · Votre demande</h1>
          <p>Que voulez-vous signaler ?</p>
          <button type="button" className="min-h-touch">Réclamation client</button>
          <button type="button" className="min-h-touch">Alerte éthique</button>
          <p>Entreprise</p>
          <p>Lieu</p>
          <p>Précisez le lieu</p>
          <p>Date de l'événement</p>
          <small>{order[1].join(" → ")}</small>
        </li>
        <li>
          <h2>Étape 2 sur 4 · Les faits</h2>
          <p>Note vocale · Parlez dans votre langue, 60 s maximum</p>
          <p>Que s'est-il passé ?</p>
          <p>Où ?</p>
          <p>Quel impact ?</p>
          <p>Photo ou PDF</p>
          <small>{order[2].join(" → ")}</small>
        </li>
        <li>
          <h2>Étape 3 sur 4 · Identité</h2>
          <p>Rester anonyme</p>
          <p>Donner mon nom</p>
          <p>Nom · E-mail · Téléphone</p>
          <small>{order[3].join(" → ")}</small>
        </li>
        <li>
          <h2>Étape 4 sur 4 · Vérification</h2>
          <p>Vérifiez avant d'envoyer</p>
          <button type="button" className="min-h-touch bg-brand text-white">Envoyer</button>
        </li>
      </ol>
      <p className="px-4 text-sm text-muted">Aucun recours externe n'est proposé sur ce portail. Tenant : {slug}</p>
    </main>
  );
}
