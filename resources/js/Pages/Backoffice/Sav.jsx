import { Head } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';
import BackofficeShell from '../../Components/BackofficeShell';
import { Badge, Banner, Button, Card, EmptyState, Spinner } from '../../Components/ui';
import { apiRequest, pendingMessage } from '../../lib/http';
import { complaintStatus, urgencyLevels } from '../../lib/labels';

const FILTERS = [
    { id: 'all', label: 'Tous' },
    { id: 'sla_soon', label: 'SLA proche' },
    { id: 'sla_late', label: 'SLA dépassé' },
    { id: 'contested', label: 'Contestées' },
];

export default function Sav({ viewer = {}, tenant = {} }) {
    const [filter, setFilter] = useState('all');
    const [listState, setListState] = useState('loading');
    const [listMessage, setListMessage] = useState('');
    const [items, setItems] = useState([]);
    const [selectedId, setSelectedId] = useState(null);
    const [detail, setDetail] = useState(null);
    const [detailState, setDetailState] = useState('idle');

    useEffect(() => {
        let cancelled = false;

        (async () => {
            setListState('loading');
            const result = await apiRequest('/api/v1/complaints');
            if (cancelled) return;

            if (!result.ok) {
                setItems([]);
                setListState('error');
                setListMessage(pendingMessage(result.payload, 'La file des dossiers n\'a pas pu être chargée.'));
                return;
            }

            const rows = Array.isArray(result.payload?.data) ? result.payload.data : [];
            setItems(rows);
            setListState(rows.length ? 'ready' : 'empty');
        })();

        return () => {
            cancelled = true;
        };
    }, []);

    const visible = useMemo(() => {
        if (filter === 'all') return items;
        if (filter === 'contested') return items.filter((item) => (item.contest_count || 0) > 0);
        if (filter === 'sla_late') return items.filter((item) => item.sla_state === 'late');
        if (filter === 'sla_soon') return items.filter((item) => item.sla_state === 'soon');
        return items;
    }, [filter, items]);

    async function openCase(id) {
        setSelectedId(id);
        setDetailState('loading');
        const result = await apiRequest(`/api/v1/complaints/${id}`);
        if (!result.ok) {
            setDetail(null);
            setDetailState('error');
            return;
        }
        setDetail(result.payload);
        setDetailState('ready');
    }

    const selected = detail || visible.find((item) => item.id === selectedId) || null;
    const urgency = urgencyLevels[selected?.urgency] || urgencyLevels.normal;
    const status = complaintStatus[selected?.status] || complaintStatus.submitted;

    return (
        <BackofficeShell title="Back-office SAV" tenant={tenant} viewer={viewer}>
            <Head title={`SAV · ${tenant.displayName || 'Back-office'}`} />

            <div className="mb-4 flex flex-wrap gap-2" role="tablist" aria-label="Filtres de la file">
                {FILTERS.map((item) => (
                    <Button
                        key={item.id}
                        variant={filter === item.id ? 'primary' : 'secondary'}
                        onClick={() => setFilter(item.id)}
                    >
                        {item.label}
                    </Button>
                ))}
            </div>

            {listState === 'loading' ? <Spinner label="Chargement de la file" /> : null}
            {listState === 'error' ? <Banner tone="error">{listMessage}</Banner> : null}

            <div className="mt-4 grid gap-4 lg:grid-cols-2">
                <Card>
                    <h2 className="text-lg font-semibold">File des dossiers</h2>
                    {listState === 'empty' || (listState === 'error' && visible.length === 0) ? (
                        <div className="mt-4">
                            <EmptyState title="Aucun dossier dans cette vue">
                                Les réclamations apparaîtront ici dès que la file sera alimentée.
                            </EmptyState>
                        </div>
                    ) : (
                        <ul className="mt-4 grid gap-2">
                            {visible.map((item) => (
                                <li key={item.id}>
                                    <button
                                        type="button"
                                        onClick={() => openCase(item.id)}
                                        className={`w-full rounded-control border px-3 py-3 text-left ${
                                            selectedId === item.id ? 'border-brand bg-page' : 'border-line bg-card'
                                        }`}
                                    >
                                        <p className="font-semibold">{item.reference}</p>
                                        <p className="text-sm text-muted">{item.title}</p>
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                </Card>

                <Card>
                    <h2 className="text-lg font-semibold">Faits et preuves</h2>
                    {detailState === 'loading' ? <div className="mt-4"><Spinner label="Chargement de la fiche" /></div> : null}
                    {!selected ? (
                        <div className="mt-4">
                            <EmptyState title="Sélectionnez un dossier">
                                La fiche s'ouvre en deux colonnes : file à gauche, faits et preuves à droite.
                            </EmptyState>
                        </div>
                    ) : (
                        <div className="mt-4 grid gap-4">
                            <div className="flex flex-wrap gap-2">
                                <Badge bg={urgency.bg} fg={urgency.fg}>{urgency.label}</Badge>
                                <Badge bg={status.bg} fg={status.fg}>{status.label}</Badge>
                            </div>
                            <p className="text-sm text-muted">SLA interne</p>
                            <div>
                                <h3 className="font-semibold">Que s'est-il passé ?</h3>
                                <p className="mt-1 text-sm">{selected.narrative || '—'}</p>
                            </div>
                            <div>
                                <h3 className="font-semibold">Où ?</h3>
                                <p className="mt-1 text-sm">{selected.fact_where || '—'}</p>
                            </div>
                            <div>
                                <h3 className="font-semibold">Quel impact ?</h3>
                                <p className="mt-1 text-sm">{selected.fact_impact || '—'}</p>
                            </div>
                            <div>
                                <h3 className="font-semibold">Modèles de réponse</h3>
                                <p className="mt-1 text-sm text-muted">Les modèles rapides s'affichent ici lorsqu'ils sont activés.</p>
                            </div>
                            <div>
                                <h3 className="font-semibold">Historique</h3>
                                <p className="mt-1 text-sm text-muted">Les événements du dossier apparaîtront dans cette colonne.</p>
                            </div>
                            <p className="text-sm text-muted">Transcription de la note vocale : prévue en V2.</p>
                        </div>
                    )}
                    {detailState === 'error' ? (
                        <div className="mt-4">
                            <Banner tone="error">La fiche n'a pas pu être chargée.</Banner>
                        </div>
                    ) : null}
                </Card>
            </div>
        </BackofficeShell>
    );
}
