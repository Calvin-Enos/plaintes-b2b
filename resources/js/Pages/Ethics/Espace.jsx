import { Head } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import BackofficeShell from '../../Components/BackofficeShell';
import { Badge, Banner, Button, Card, EmptyState, Spinner } from '../../Components/ui';
import { apiRequest, pendingMessage } from '../../lib/http';
import { ethicsStatus, urgencyLevels } from '../../lib/labels';

export default function Espace({ viewer = {}, tenant = {}, mfaVerified = false }) {
    const [listState, setListState] = useState('loading');
    const [listMessage, setListMessage] = useState('');
    const [cases, setCases] = useState([]);
    const [selected, setSelected] = useState(null);
    const [auditState, setAuditState] = useState('loading');
    const [auditMessage, setAuditMessage] = useState('');
    const [auditLogs, setAuditLogs] = useState([]);
    const [verifyMessage, setVerifyMessage] = useState('');

    useEffect(() => {
        let cancelled = false;

        (async () => {
            const [casesResult, auditResult] = await Promise.all([
                apiRequest('/api/v1/ethics/cases'),
                apiRequest('/api/v1/audit/logs'),
            ]);
            if (cancelled) return;

            if (!casesResult.ok) {
                setCases([]);
                setListState('error');
                setListMessage(pendingMessage(casesResult.payload, "Les dossiers Éthique n'ont pas pu être chargés."));
            } else {
                const rows = Array.isArray(casesResult.payload?.data) ? casesResult.payload.data : [];
                setCases(rows);
                setListState(rows.length ? 'ready' : 'empty');
            }

            if (!auditResult.ok) {
                setAuditLogs([]);
                setAuditState('error');
                setAuditMessage(
                    casesResult.ok
                        ? pendingMessage(auditResult.payload, "Le journal d'audit n'a pas pu être chargé.")
                        : '',
                );
            } else {
                const rows = Array.isArray(auditResult.payload?.data) ? auditResult.payload.data : [];
                setAuditLogs(rows);
                setAuditState(rows.length ? 'ready' : 'empty');
            }
        })();

        return () => {
            cancelled = true;
        };
    }, []);

    async function verifyChain() {
        setVerifyMessage('');
        const result = await apiRequest('/api/v1/audit/verify', { method: 'POST', body: { scope: 'ethics' } });
        setVerifyMessage(
            result.ok
                ? 'Chaîne vérifiée.'
                : pendingMessage(result.payload, "La vérification de la chaîne n'a pas abouti."),
        );
    }

    const severity = urgencyLevels[selected?.severity] || urgencyLevels.normal;
    const status = ethicsStatus[selected?.status] || ethicsStatus.submitted_sealed;

    return (
        <BackofficeShell title="Espace Éthique, dossier confidentiel" tenant={tenant} viewer={viewer} ethics>
            <Head title={`Éthique · ${tenant.displayName || 'Espace Éthique'}`} />

            <div className="mb-4 rounded-card bg-ethics px-4 py-3 text-white">
                <p className="font-semibold">Référent Éthique{mfaVerified ? ', 2FA validée' : ''}</p>
                <p className="text-sm text-white/90">
                    Lanceur d'alerte anonyme. Aucune identité, aucune adresse IP, métadonnées retirées.
                </p>
            </div>

            {listState === 'loading' ? <Spinner label="Chargement des dossiers scellés" /> : null}
            {listState === 'error' ? <Banner tone="error">{listMessage}</Banner> : null}

            <div className="mt-4 grid gap-4 lg:grid-cols-2">
                <Card>
                    <h2 className="text-lg font-semibold">Dossiers confidentiels</h2>
                    {listState === 'empty' || (listState === 'error' && cases.length === 0) ? (
                        <div className="mt-4">
                            <EmptyState title="Aucun dossier visible">
                                Les alertes restent scellées tant qu'aucun dossier n'est ouvert.
                            </EmptyState>
                        </div>
                    ) : (
                        <ul className="mt-4 grid gap-2">
                            {cases.map((item) => (
                                <li key={item.id}>
                                    <button
                                        type="button"
                                        onClick={() => setSelected(item)}
                                        className="w-full rounded-control border border-line px-3 py-3 text-left"
                                    >
                                        <p className="font-semibold">{item.reference}</p>
                                        <p className="text-sm text-muted">Contenu chiffré</p>
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                </Card>

                <Card className="bg-ethics-soft">
                    <h2 className="text-lg font-semibold">Fiche scellée</h2>
                    {!selected ? (
                        <div className="mt-4">
                            <EmptyState title="Sélectionnez un dossier">
                                Le titre et le récit restent chiffrés. Seul le Référent habilité les ouvre.
                            </EmptyState>
                        </div>
                    ) : (
                        <div className="mt-4 grid gap-3">
                            <div className="flex flex-wrap gap-2">
                                <Badge bg={severity.bg} fg={severity.fg}>{severity.label}</Badge>
                                <Badge bg={status.bg} fg={status.fg}>{status.label}</Badge>
                            </div>
                            <p className="text-sm">Référence {selected.reference}</p>
                            <p className="text-sm text-muted">Le récit n'est lisible qu'après déchiffrement habilité.</p>
                        </div>
                    )}
                </Card>
            </div>

            <Card className="mt-4">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <h2 className="text-lg font-semibold">Journal d'audit chaîné SHA-256</h2>
                    <div className="flex flex-wrap gap-2">
                        <Button variant="ethics" onClick={verifyChain}>Vérifier la chaîne</Button>
                        <Button variant="secondary" type="button">Export PDF horodaté</Button>
                    </div>
                </div>
                {auditState === 'loading' ? <div className="mt-4"><Spinner label="Chargement du journal" /></div> : null}
                {auditState === 'error' && auditMessage ? <div className="mt-4"><Banner tone="error">{auditMessage}</Banner></div> : null}
                {auditState === 'empty' || (auditState === 'error' && auditLogs.length === 0) ? (
                    <div className="mt-4">
                        <EmptyState title="Journal en attente d'affichage">
                            Chaque événement est chaîné. Une altération est détectée à la vérification.
                        </EmptyState>
                    </div>
                ) : null}
                {auditLogs.length > 0 ? (
                    <ol className="mt-4 grid gap-2">
                        {auditLogs.map((log) => (
                            <li key={log.id || log.seq} className="rounded-control border border-line px-3 py-2 text-sm">
                                #{log.seq} · {log.event_type}
                            </li>
                        ))}
                    </ol>
                ) : null}
                {verifyMessage ? <div className="mt-3"><Banner>{verifyMessage}</Banner></div> : null}
            </Card>
        </BackofficeShell>
    );
}
