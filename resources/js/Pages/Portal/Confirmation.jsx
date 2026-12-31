import { Head } from '@inertiajs/react';
import { useState } from 'react';
import PortalShell from '../../Components/PortalShell';
import { Banner, Button, Card, EmptyState } from '../../Components/ui';
import { apiRequest, pendingMessage } from '../../lib/http';

export default function Confirmation({
    slug,
    portal = {},
    trackingKey = '',
    reference = '',
    externalRecourse = false,
}) {
    const [copied, setCopied] = useState(false);
    const [receiptState, setReceiptState] = useState('idle');
    const [receiptMessage, setReceiptMessage] = useState('');
    const hasKey = Boolean(trackingKey);

    async function copyKey() {
        if (!hasKey) return;
        try {
            await navigator.clipboard.writeText(trackingKey);
            setCopied(true);
        } catch {
            setCopied(false);
        }
    }

    async function downloadReceipt() {
        setReceiptState('loading');
        const result = await apiRequest('/api/v1/public/anonymous/tracking/case/receipt');
        if (!result.ok) {
            setReceiptState('error');
            setReceiptMessage(pendingMessage(result.payload, 'Le récépissé n\'est pas encore disponible.'));
            return;
        }
        setReceiptState('ready');
    }

    return (
        <PortalShell portal={portal} eyebrow="Confirmation">
            <Head title={`Dépôt enregistré · ${portal.displayName || slug}`} />

            {hasKey ? (
                <>
                    <h1 className="text-2xl font-semibold">Dépôt enregistré</h1>
                    <p className="mt-2 text-muted">Gardez cette clé. Elle sert à suivre votre dossier.</p>
                    {reference ? <p className="mt-1 text-sm text-muted">Référence {reference}</p> : null}

                    <Card className="mt-5 border-2 border-brand">
                        <p className="text-xs font-bold uppercase tracking-wide text-muted">Clé de suivi</p>
                        <p className="mt-2 break-all font-mono text-2xl font-bold">{trackingKey}</p>
                        <div className="mt-4 grid gap-2 sm:grid-cols-3">
                            <Button onClick={copyKey}>{copied ? 'Clé copiée' : 'Copier la clé'}</Button>
                            <Button variant="secondary" onClick={downloadReceipt} disabled={receiptState === 'loading'}>
                                Télécharger le récépissé
                            </Button>
                            <Button variant="secondary" onClick={() => window.location.assign(`/p/${slug}/suivi`)}>
                                Accéder au suivi
                            </Button>
                        </div>
                        {receiptState === 'error' ? <div className="mt-3"><Banner tone="error">{receiptMessage}</Banner></div> : null}
                    </Card>
                </>
            ) : (
                <>
                    <h1 className="text-2xl font-semibold">Confirmation du dépôt</h1>
                    <p className="mt-2 text-muted">
                        La clé de suivi s'affiche ici dès que le dépôt est enregistré.
                    </p>
                    <div className="mt-5">
                        <EmptyState title="Aucune clé à afficher pour le moment">
                            Déposez une demande, puis revenez sur cet écran avec la clé remise à la fin de l'envoi.
                        </EmptyState>
                    </div>
                    <Card className="mt-4 border-2 border-dashed border-brand">
                        <p className="text-xs font-bold uppercase tracking-wide text-muted">Clé de suivi</p>
                        <p className="mt-2 font-mono text-2xl font-bold text-muted">••••-••••-••••</p>
                    </Card>
                </>
            )}

            <div className="mt-6 flex flex-col gap-2 sm:flex-row">
                <Button onClick={() => window.location.assign(`/p/${slug}`)}>Nouveau dépôt</Button>
                <Button variant="secondary" onClick={() => window.location.assign(`/p/${slug}/suivi`)}>
                    Ouvrir le suivi
                </Button>
            </div>
            {externalRecourse ? <p className="sr-only">recours</p> : null}
        </PortalShell>
    );
}
