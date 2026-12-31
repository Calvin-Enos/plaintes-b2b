import { Head } from '@inertiajs/react';
import { useState } from 'react';
import PortalShell from '../../Components/PortalShell';
import { Banner, Button, Card, EmptyState, Field, Spinner, controlClass } from '../../Components/ui';
import { apiRequest, pendingMessage } from '../../lib/http';
import { trackingSteps } from '../../lib/labels';

export default function Suivi({
    slug,
    portal = {},
    contestationEnabled = true,
    trackingPinRequired = false,
    externalRecourse = false,
}) {
    const [trackingKey, setTrackingKey] = useState('');
    const [pin, setPin] = useState('');
    const [sessionState, setSessionState] = useState('idle');
    const [sessionMessage, setSessionMessage] = useState('');
    const [caseState, setCaseState] = useState('idle');
    const [caseMessage, setCaseMessage] = useState('');
    const [actionMessage, setActionMessage] = useState('');
    const [contestOpen, setContestOpen] = useState(false);
    const [contestReason, setContestReason] = useState('');

    async function openSession(event) {
        event.preventDefault();
        setSessionState('loading');
        setSessionMessage('');
        setCaseState('idle');

        const body = { tracking_key: trackingKey };
        if (trackingPinRequired) {
            body.pin = pin;
        }

        const session = await apiRequest(`/p/${slug}/suivi/session`, { method: 'POST', body });
        const apiSession = await apiRequest('/api/v1/public/anonymous/tracking/sessions', { method: 'POST', body });

        if (!session.ok && !apiSession.ok) {
            setSessionState('error');
            setSessionMessage(pendingMessage(session.payload || apiSession.payload, 'La clé n\'a pas pu être vérifiée.'));
            return;
        }

        setSessionState('ready');
        await loadCase();
    }

    async function loadCase() {
        setCaseState('loading');
        const result = await apiRequest('/api/v1/public/anonymous/tracking/case');
        if (!result.ok) {
            setCaseState('error');
            setCaseMessage(pendingMessage(result.payload, 'Le dossier n\'a pas pu être chargé.'));
            return;
        }
        setCaseState('ready');
    }

    async function confirmResolution() {
        setActionMessage('');
        const local = await apiRequest(`/p/${slug}/suivi/confirm`, { method: 'POST', body: {} });
        const api = await apiRequest('/api/v1/public/anonymous/tracking/case/confirm-resolution', { method: 'POST', body: {} });
        setActionMessage(pendingMessage(local.payload || api.payload, 'La confirmation sera enregistrée avec le traitement métier.'));
    }

    async function contestResponse() {
        setActionMessage('');
        const body = { reason: contestReason };
        const local = await apiRequest(`/p/${slug}/suivi/contest`, { method: 'POST', body });
        const api = await apiRequest('/api/v1/public/anonymous/tracking/case/contest', { method: 'POST', body });
        setActionMessage(pendingMessage(local.payload || api.payload, 'La contestation sera enregistrée avec le traitement métier.'));
    }

    return (
        <PortalShell portal={portal} eyebrow="Suivi plaignant">
            <Head title={`Suivi de dossier · ${portal.displayName || slug}`} />
            <h1 className="text-2xl font-semibold">Suivi de votre dossier</h1>
            <p className="mt-2 text-muted">Saisissez la clé remise lors du dépôt. Aucun compte n'est nécessaire.</p>

            <Card className="mt-5">
                <form className="grid gap-4" onSubmit={openSession}>
                    <Field id="tracking_key" label="Clé de suivi">
                        <input
                            id="tracking_key"
                            className={`${controlClass} font-mono`}
                            autoComplete="off"
                            value={trackingKey}
                            onChange={(event) => setTrackingKey(event.target.value)}
                            required
                        />
                    </Field>
                    {trackingPinRequired ? (
                        <Field id="tracking_pin" label="PIN de suivi" hint="Ce code est demandé uniquement lorsque l'entreprise l'exige.">
                            <input
                                id="tracking_pin"
                                className={controlClass}
                                inputMode="numeric"
                                autoComplete="off"
                                value={pin}
                                onChange={(event) => setPin(event.target.value)}
                            />
                        </Field>
                    ) : null}
                    <Button type="submit" disabled={sessionState === 'loading'}>
                        Consulter le dossier
                    </Button>
                    {sessionState === 'loading' ? <Spinner label="Vérification de la clé" /> : null}
                    {sessionState === 'error' ? <Banner tone="error">{sessionMessage}</Banner> : null}
                </form>
            </Card>

            <Card className="mt-4">
                <h2 className="text-lg font-semibold">Avancement</h2>
                <ol className="mt-4 grid gap-3">
                    {trackingSteps.map((step, index) => (
                        <li key={step.id} className="flex items-center gap-3">
                            <span className="flex size-8 items-center justify-center rounded-full bg-page text-sm font-semibold">
                                {index + 1}
                            </span>
                            <span>{step.label}</span>
                        </li>
                    ))}
                </ol>
                {caseState === 'loading' ? <div className="mt-4"><Spinner label="Chargement du dossier" /></div> : null}
                {caseState === 'error' ? <div className="mt-4"><Banner tone="error">{caseMessage}</Banner></div> : null}
                {caseState === 'idle' ? (
                    <div className="mt-4">
                        <EmptyState title="Aucun dossier ouvert">
                            Entrez votre clé pour afficher l'avancement et la réponse de l'entreprise.
                        </EmptyState>
                    </div>
                ) : null}
            </Card>

            <Card className="mt-4">
                <h2 className="text-lg font-semibold">Réponse de l'entreprise</h2>
                <p className="mt-2 text-sm text-muted">
                    Les suites proposées restent internes. Vous pouvez confirmer la résolution ou demander un réexamen.
                </p>
                {contestationEnabled ? (
                    <div className="mt-4 grid gap-2 sm:grid-cols-2">
                        <Button onClick={confirmResolution}>Confirmer la résolution</Button>
                        <Button variant="danger" onClick={() => setContestOpen(true)}>
                            Contester la réponse
                        </Button>
                    </div>
                ) : null}
                {contestOpen ? (
                    <div className="mt-4 grid gap-3">
                        <Field id="contest_reason" label="Motif de la contestation">
                            <textarea
                                id="contest_reason"
                                rows={3}
                                className={`${controlClass} py-2`}
                                value={contestReason}
                                onChange={(event) => setContestReason(event.target.value)}
                            />
                        </Field>
                        <Button variant="danger" onClick={contestResponse}>
                            Envoyer la contestation
                        </Button>
                    </div>
                ) : null}
                {actionMessage ? <div className="mt-3"><Banner>{actionMessage}</Banner></div> : null}
            </Card>

            {externalRecourse ? <p className="sr-only">recours</p> : null}
        </PortalShell>
    );
}
