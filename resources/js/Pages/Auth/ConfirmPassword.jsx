import { useForm } from '@inertiajs/react';

export default function ConfirmPassword() {
    const { data, setData, post, processing, errors } = useForm({ password: '' });

    return (
        <main className="min-h-screen bg-page text-ink px-4 py-10">
            <h1 className="text-2xl font-semibold">Confirmer le mot de passe</h1>
            <form
                className="mt-6 grid max-w-md gap-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    post('/user/confirm-password');
                }}
            >
                <input
                    className="min-h-touch rounded-control border border-line px-3"
                    type="password"
                    value={data.password}
                    onChange={(e) => setData('password', e.target.value)}
                />
                {errors.password ? <span className="text-sm">{errors.password}</span> : null}
                <button className="min-h-touch rounded-control bg-brand text-white" disabled={processing} type="submit">
                    Confirmer
                </button>
            </form>
        </main>
    );
}
