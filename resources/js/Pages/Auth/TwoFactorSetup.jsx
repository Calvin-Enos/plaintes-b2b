import { useForm } from '@inertiajs/react';
import { useState } from 'react';

function xsrfToken() {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
}

export default function TwoFactorSetup({ mfaRequired, enabled, pendingConfirmation }) {
    const confirmForm = useForm({ code: '' });
    const [qr, setQr] = useState(null);
    const [recoveryCodes, setRecoveryCodes] = useState([]);
    const [error, setError] = useState('');

    async function enable() {
        setError('');
        const response = await fetch('/user/two-factor-authentication', {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-XSRF-TOKEN': xsrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        });

        if (response.status === 423 || response.redirected) {
            window.location.href = '/user/confirm-password';
            return;
        }

        if (!response.ok) {
            setError('Impossible d’activer la 2FA. Confirmez d’abord le mot de passe.');
            return;
        }

        const qrResponse = await fetch('/user/two-factor-qr-code', {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        });
        const codesResponse = await fetch('/user/two-factor-recovery-codes', {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        });

        if (qrResponse.ok) {
            setQr(await qrResponse.json());
        }
        if (codesResponse.ok) {
            setRecoveryCodes(await codesResponse.json());
        }
    }

    return (
        <main className="min-h-screen bg-page text-ink px-4 py-10">
            <h1 className="text-2xl font-semibold">Double authentification</h1>
            <p className="mt-2 text-sm text-muted">
                {mfaRequired
                    ? 'La 2FA TOTP est obligatoire pour ce compte. Conservez les codes de récupération hors ligne.'
                    : 'Activez un second facteur TOTP pour protéger ce compte.'}
            </p>
            {enabled ? <p className="mt-4">La 2FA est déjà confirmée.</p> : null}
            {error ? <p className="mt-4 text-sm">{error}</p> : null}
            {!enabled ? (
                <button className="mt-6 min-h-touch rounded-control bg-brand px-4 text-white" type="button" onClick={enable}>
                    {pendingConfirmation ? 'Afficher le QR et les codes' : 'Activer la 2FA'}
                </button>
            ) : null}
            {qr?.svg ? <div className="mt-6" dangerouslySetInnerHTML={{ __html: qr.svg }} /> : null}
            {recoveryCodes.length > 0 ? (
                <ul className="mt-4 grid gap-1 font-mono text-sm">
                    {recoveryCodes.map((code) => (
                        <li key={code}>{code}</li>
                    ))}
                </ul>
            ) : null}
            {!enabled ? (
                <form
                    className="mt-6 grid max-w-md gap-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        confirmForm.post('/user/confirmed-two-factor-authentication');
                    }}
                >
                    <label className="grid gap-1">
                        <span>Code TOTP de confirmation</span>
                        <input
                            className="min-h-touch rounded-control border border-line px-3"
                            value={confirmForm.data.code}
                            onChange={(e) => confirmForm.setData('code', e.target.value)}
                        />
                    </label>
                    <button className="min-h-touch rounded-control bg-brand text-white" disabled={confirmForm.processing} type="submit">
                        Confirmer
                    </button>
                </form>
            ) : null}
        </main>
    );
}
