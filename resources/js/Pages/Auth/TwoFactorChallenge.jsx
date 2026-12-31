import { useForm } from '@inertiajs/react';

export default function TwoFactorChallenge() {
    const { data, setData, post, processing, errors } = useForm({
        code: '',
        recovery_code: '',
    });

    return (
        <main className="min-h-screen bg-page text-ink px-4 py-10">
            <h1 className="text-2xl font-semibold">Vérification 2FA</h1>
            <form
                className="mt-6 grid max-w-md gap-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    post('/two-factor-challenge');
                }}
            >
                <label className="grid gap-1">
                    <span>Code TOTP</span>
                    <input
                        className="min-h-touch rounded-control border border-line px-3"
                        value={data.code}
                        onChange={(e) => setData('code', e.target.value)}
                    />
                    {errors.code ? <span className="text-sm">{errors.code}</span> : null}
                </label>
                <button className="min-h-touch rounded-control bg-brand text-white" disabled={processing} type="submit">
                    Valider
                </button>
            </form>
        </main>
    );
}
