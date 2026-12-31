import { Head } from '@inertiajs/react';
import { useEffect, useMemo, useRef, useState } from 'react';
import PortalShell from '../../Components/PortalShell';
import { Banner, Button, Card, Field, Spinner, controlClass } from '../../Components/ui';
import { formOrderV1 } from '../../design-tokens';
import { apiRequest, pendingMessage } from '../../lib/http';

const STEPS = formOrderV1;
const OTHER_PLACE = 'other';
const UPLOAD_STATES = {
    empty: 'Aucun fichier',
    selected: 'Fichier choisi',
    uploading: 'Envoi en cours',
    processing: 'Retrait des métadonnées',
    ready: 'Fichier prêt',
    error: 'Échec du fichier',
};

const emptyForm = {
    nature: '',
    company: '',
    place: '',
    place_free: '',
    event_date: '',
    voice_note: null,
    what: '',
    where: '',
    impact: '',
    proofs: [],
    mode: 'anonymous',
    name: '',
    email: '',
    phone: '',
};

function orderFromProps(formOrder) {
    if (!formOrder) {
        return Object.fromEntries(STEPS.map((step) => [step.step, step.fields]));
    }

    return formOrder;
}

export default function Depot({ slug, portal = {}, formOrder = null, externalRecourse = false }) {
    const order = orderFromProps(formOrder);
    const [step, setStep] = useState(1);
    const [form, setForm] = useState({ ...emptyForm, company: portal.displayName || '' });
    const [errors, setErrors] = useState({});
    const [uploadState, setUploadState] = useState('empty');
    const [voiceState, setVoiceState] = useState('idle');
    const [voiceSeconds, setVoiceSeconds] = useState(0);
    const [submitState, setSubmitState] = useState('idle');
    const [submitMessage, setSubmitMessage] = useState('');
    const recorderRef = useRef(null);
    const chunksRef = useRef([]);
    const timerRef = useRef(null);

    const ethics = form.nature === 'ethics';
    const current = STEPS[step - 1];
    const places = useMemo(
        () => [...(portal.branches || []), { id: OTHER_PLACE, name: 'Autre lieu / en ligne', city: null }],
        [portal.branches],
    );

    useEffect(() => () => stopVoice(false), []);

    function update(patch) {
        setForm((prev) => ({ ...prev, ...patch }));
    }

    function validate(targetStep) {
        const next = {};

        if (targetStep === 1) {
            if (!form.nature) next.nature = 'Choisissez le type de demande.';
            if (!form.place) next.place = 'Indiquez le lieu.';
            if (form.place === OTHER_PLACE && !form.place_free.trim()) {
                next.place_free = 'Précisez le lieu ou le canal en ligne.';
            }
            if (!form.event_date) next.event_date = "Indiquez la date de l'événement.";
        }

        if (targetStep === 2) {
            if (!form.what.trim()) next.what = 'Décrivez ce qui s\'est passé.';
            if (!form.where.trim()) next.where = 'Indiquez où cela s\'est produit.';
            if (!form.impact.trim()) next.impact = "Précisez l'impact.";
        }

        if (targetStep === 3 && form.mode === 'nominative') {
            if (!form.name.trim()) next.name = 'Indiquez votre nom.';
            if (form.email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.email)) {
                next.email = "L'e-mail n'est pas valide.";
            }
        }

        setErrors(next);
        return Object.keys(next).length === 0;
    }

    function goNext() {
        if (!validate(step)) return;
        setStep((value) => Math.min(4, value + 1));
    }

    function goBack() {
        setErrors({});
        setStep((value) => Math.max(1, value - 1));
    }

    async function startVoice() {
        if (!navigator.mediaDevices?.getUserMedia) {
            setVoiceState('error');
            return;
        }

        try {
            const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
            const recorder = new MediaRecorder(stream);
            chunksRef.current = [];
            recorder.ondataavailable = (event) => {
                if (event.data.size > 0) chunksRef.current.push(event.data);
            };
            recorder.onstop = () => {
                stream.getTracks().forEach((track) => track.stop());
                const blob = new Blob(chunksRef.current, { type: recorder.mimeType || 'audio/webm' });
                update({ voice_note: blob });
                setVoiceState('ready');
            };
            recorderRef.current = recorder;
            recorder.start();
            setVoiceSeconds(0);
            setVoiceState('recording');
            timerRef.current = window.setInterval(() => {
                setVoiceSeconds((value) => {
                    if (value + 1 >= 60) {
                        stopVoice(true);
                        return 60;
                    }
                    return value + 1;
                });
            }, 1000);
        } catch {
            setVoiceState('error');
        }
    }

    function stopVoice(keep) {
        window.clearInterval(timerRef.current);
        if (recorderRef.current && recorderRef.current.state !== 'inactive') {
            recorderRef.current.stop();
        } else if (!keep) {
            setVoiceState('idle');
        }
    }

    async function onProofs(event) {
        const files = Array.from(event.target.files || []);
        if (files.length === 0) {
            setUploadState('empty');
            update({ proofs: [] });
            return;
        }

        update({ proofs: files });
        setUploadState('selected');
        setUploadState('uploading');

        const body = new FormData();
        files.forEach((file) => body.append('files[]', file));
        const result = await apiRequest(`/api/v1/public/anonymous/portals/${slug}/uploads`, {
            method: 'POST',
            body,
        });

        if (result.status === 501) {
            setUploadState('error');
            return;
        }

        if (!result.ok) {
            setUploadState('error');
            return;
        }

        setUploadState('processing');
        setUploadState('ready');
    }

    async function submit() {
        setSubmitState('loading');
        setSubmitMessage('');

        const payload = {
            nature: form.nature,
            branch_id: form.place === OTHER_PLACE ? null : form.place,
            location_other: form.place === OTHER_PLACE ? form.place_free : null,
            event_date: form.event_date,
            narrative: form.what,
            fact_where: form.where,
            fact_impact: form.impact,
            submission_mode: ethics ? 'anonymous' : form.mode,
            contact: !ethics && form.mode === 'nominative'
                ? { name: form.name, email: form.email, phone: form.phone }
                : null,
        };

        const result = await apiRequest(`/p/${slug}/submissions`, { method: 'POST', body: payload });
        await apiRequest(`/api/v1/public/anonymous/portals/${slug}/submissions`, { method: 'POST', body: payload });

        if (result.ok) {
            window.location.assign(`/p/${slug}/confirmation`);
            return;
        }

        setSubmitState('error');
        setSubmitMessage(pendingMessage(result.payload, "L'envoi n'a pas abouti. Réessayez dans un instant."));
    }

    const placeLabel = form.place === OTHER_PLACE
        ? form.place_free
        : places.find((place) => place.id === form.place)?.name || '—';

    return (
        <PortalShell portal={portal} eyebrow="Portail plaignant" ethics={ethics}>
            <Head title={`Déposer une demande · ${portal.displayName || slug}`} />

            <ol className="mb-6 grid grid-cols-4 gap-2" aria-label="Étapes du formulaire">
                {STEPS.map((item) => (
                    <li key={item.step}>
                        <p className={`text-xs font-semibold ${item.step === step ? 'text-brand' : 'text-muted'}`}>
                            {item.step}. {item.name}
                        </p>
                        <span
                            className={`mt-1 block h-1.5 rounded-full ${item.step <= step ? 'bg-brand' : 'bg-line'}`}
                            aria-hidden="true"
                        />
                    </li>
                ))}
            </ol>

            {ethics ? (
                <div className="mb-4 rounded-card bg-ethics px-4 py-3 text-white">
                    <p className="font-semibold">Alerte éthique</p>
                    <p className="text-sm text-white/90">
                        Le dépôt anonyme est obligatoire. Le dossier est traité dans un espace séparé.
                    </p>
                </div>
            ) : null}

            <Card>
                <p className="text-sm font-semibold text-muted">Étape {step} sur 4</p>
                <h1 className="mt-1 text-2xl font-semibold">{current.name}</h1>
                <p className="sr-only">{(order[step] || []).join(', ')}</p>

                {step === 1 ? (
                    <div className="mt-5 grid gap-5">
                        <fieldset className="grid gap-2">
                            <legend className="text-sm font-semibold">Que voulez-vous signaler ?</legend>
                            <div className="grid gap-2 sm:grid-cols-2">
                                <Choice
                                    selected={form.nature === 'complaint'}
                                    onClick={() => update({ nature: 'complaint', mode: form.mode })}
                                >
                                    Réclamation client
                                </Choice>
                                {portal.ethicsEnabled !== false ? (
                                    <Choice
                                        selected={form.nature === 'ethics'}
                                        ethics
                                        onClick={() => update({ nature: 'ethics', mode: 'anonymous', name: '', email: '', phone: '' })}
                                    >
                                        Alerte éthique
                                    </Choice>
                                ) : null}
                            </div>
                            {errors.nature ? <p className="text-sm text-[#8F1D1D]" role="alert">{errors.nature}</p> : null}
                        </fieldset>

                        <Field id="company" label="Entreprise">
                            <input id="company" className={controlClass} value={form.company} readOnly />
                        </Field>

                        <Field id="place" label="Lieu" error={errors.place}>
                            <select
                                id="place"
                                className={controlClass}
                                value={form.place}
                                onChange={(event) => update({ place: event.target.value })}
                            >
                                <option value="">Choisir un lieu</option>
                                {places.map((place) => (
                                    <option key={place.id} value={place.id}>
                                        {place.city ? `${place.name} · ${place.city}` : place.name}
                                    </option>
                                ))}
                            </select>
                        </Field>

                        {form.place === OTHER_PLACE ? (
                            <Field id="place_free" label="Précisez le lieu" error={errors.place_free}>
                                <input
                                    id="place_free"
                                    className={controlClass}
                                    value={form.place_free}
                                    onChange={(event) => update({ place_free: event.target.value })}
                                />
                            </Field>
                        ) : null}

                        <Field id="event_date" label="Date de l'événement" error={errors.event_date}>
                            <input
                                id="event_date"
                                type="date"
                                className={controlClass}
                                value={form.event_date}
                                onChange={(event) => update({ event_date: event.target.value })}
                            />
                        </Field>
                    </div>
                ) : null}

                {step === 2 ? (
                    <div className="mt-5 grid gap-5">
                        <div className="grid gap-2">
                            <p className="text-sm font-semibold">Note vocale</p>
                            <p className="text-sm text-muted">Parlez dans votre langue, 60 s maximum.</p>
                            <div className="flex flex-wrap gap-2">
                                {voiceState !== 'recording' ? (
                                    <Button onClick={startVoice}>Enregistrer</Button>
                                ) : (
                                    <Button variant="danger" onClick={() => stopVoice(true)}>
                                        Arrêter · {voiceSeconds}s
                                    </Button>
                                )}
                                {form.voice_note ? (
                                    <Button
                                        variant="secondary"
                                        onClick={() => {
                                            update({ voice_note: null });
                                            setVoiceState('idle');
                                            setVoiceSeconds(0);
                                        }}
                                    >
                                        Effacer la note
                                    </Button>
                                ) : null}
                            </div>
                            {voiceState === 'error' ? (
                                <Banner tone="error">Le micro n'est pas disponible. Vous pouvez continuer par écrit.</Banner>
                            ) : null}
                            {voiceState === 'ready' ? <Banner tone="success">Note vocale enregistrée ({voiceSeconds}s).</Banner> : null}
                        </div>

                        <Field id="what" label="Que s'est-il passé ?" error={errors.what}>
                            <textarea
                                id="what"
                                rows={5}
                                className={`${controlClass} py-2`}
                                value={form.what}
                                onChange={(event) => update({ what: event.target.value })}
                            />
                        </Field>
                        <Field id="where" label="Où ?" error={errors.where}>
                            <input
                                id="where"
                                className={controlClass}
                                value={form.where}
                                onChange={(event) => update({ where: event.target.value })}
                            />
                        </Field>
                        <Field id="impact" label="Quel impact ?" error={errors.impact}>
                            <textarea
                                id="impact"
                                rows={3}
                                className={`${controlClass} py-2`}
                                value={form.impact}
                                onChange={(event) => update({ impact: event.target.value })}
                            />
                        </Field>

                        <Field
                            id="proofs"
                            label="Photo ou PDF"
                            hint="Les métadonnées des fichiers sont retirées avant conservation."
                        >
                            <input
                                id="proofs"
                                type="file"
                                accept="image/*,application/pdf"
                                multiple
                                className={`${controlClass} py-2`}
                                onChange={onProofs}
                            />
                            <p className="text-sm text-muted" aria-live="polite">
                                État : {UPLOAD_STATES[uploadState]}
                            </p>
                            {uploadState === 'uploading' || uploadState === 'processing' ? (
                                <Spinner label={UPLOAD_STATES[uploadState]} />
                            ) : null}
                            {uploadState === 'error' ? (
                                <Banner tone="error">
                                    L'envoi des pièces sera branché avec le traitement métier. Vous pouvez poursuivre le formulaire.
                                </Banner>
                            ) : null}
                        </Field>
                    </div>
                ) : null}

                {step === 3 ? (
                    <div className="mt-5 grid gap-5">
                        {ethics ? (
                            <Banner tone="ethics">Cette alerte reste anonyme. Aucune identité n'est demandée.</Banner>
                        ) : (
                            <fieldset className="grid gap-2">
                                <legend className="text-sm font-semibold">Identité</legend>
                                <Choice selected={form.mode === 'anonymous'} onClick={() => update({ mode: 'anonymous' })}>
                                    Rester anonyme
                                </Choice>
                                <Choice selected={form.mode === 'nominative'} onClick={() => update({ mode: 'nominative' })}>
                                    Donner mon nom
                                </Choice>
                            </fieldset>
                        )}

                        {!ethics && form.mode === 'nominative' ? (
                            <>
                                <Field id="name" label="Nom" error={errors.name}>
                                    <input
                                        id="name"
                                        className={controlClass}
                                        autoComplete="name"
                                        value={form.name}
                                        onChange={(event) => update({ name: event.target.value })}
                                    />
                                </Field>
                                <Field id="email" label="E-mail" error={errors.email}>
                                    <input
                                        id="email"
                                        type="email"
                                        className={controlClass}
                                        autoComplete="email"
                                        value={form.email}
                                        onChange={(event) => update({ email: event.target.value })}
                                    />
                                </Field>
                                <Field id="phone" label="Téléphone">
                                    <input
                                        id="phone"
                                        type="tel"
                                        className={controlClass}
                                        autoComplete="tel"
                                        value={form.phone}
                                        onChange={(event) => update({ phone: event.target.value })}
                                    />
                                </Field>
                            </>
                        ) : null}
                    </div>
                ) : null}

                {step === 4 ? (
                    <div className="mt-5 grid gap-4">
                        <p>Vérifiez avant d'envoyer.</p>
                        <SummaryRow label="Nature" value={ethics ? 'Alerte éthique' : 'Réclamation client'} onEdit={() => setStep(1)} />
                        <SummaryRow label="Lieu" value={placeLabel} onEdit={() => setStep(1)} />
                        <SummaryRow label="Faits" value={form.what} onEdit={() => setStep(2)} />
                        <SummaryRow
                            label="Identité"
                            value={ethics || form.mode === 'anonymous' ? 'Anonyme' : form.name}
                            onEdit={() => setStep(3)}
                        />
                        <SummaryRow
                            label="Pièces"
                            value={form.proofs.length ? `${form.proofs.length} fichier(s)` : 'Aucune pièce'}
                            onEdit={() => setStep(2)}
                        />
                        {submitState === 'loading' ? <Spinner label="Envoi de votre demande" /> : null}
                        {submitState === 'error' ? <Banner tone="error">{submitMessage}</Banner> : null}
                    </div>
                ) : null}

                <div className="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-between">
                    {step > 1 ? (
                        <Button variant="secondary" onClick={goBack}>
                            Retour
                        </Button>
                    ) : (
                        <span />
                    )}
                    {step < 4 ? (
                        <Button onClick={goNext}>Continuer</Button>
                    ) : (
                        <Button onClick={submit} disabled={submitState === 'loading'}>
                            Envoyer
                        </Button>
                    )}
                </div>
            </Card>

            <p className="mt-4 text-sm">
                <a className="font-semibold text-brand underline" href={`/p/${slug}/suivi`}>
                    Suivre un dossier déjà déposé
                </a>
            </p>
            {externalRecourse ? <p className="sr-only">recours</p> : null}
        </PortalShell>
    );
}

function Choice({ selected, ethics = false, onClick, children }) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-pressed={selected}
            className={`min-h-easy rounded-control border px-4 text-left font-semibold ${
                selected
                    ? ethics
                        ? 'border-ethics bg-ethics text-white'
                        : 'border-brand bg-brand text-brand-on'
                    : 'border-line bg-card text-ink'
            }`}
        >
            {children}
        </button>
    );
}

function SummaryRow({ label, value, onEdit }) {
    return (
        <div className="flex items-start justify-between gap-3 border-b border-line pb-3">
            <div>
                <p className="text-sm text-muted">{label}</p>
                <p className="font-medium">{value || '—'}</p>
            </div>
            <Button variant="ghost" onClick={onEdit}>
                Modifier
            </Button>
        </div>
    );
}
