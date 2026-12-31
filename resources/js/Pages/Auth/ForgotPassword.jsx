import { useForm } from '@inertiajs/react';

export default function ForgotPassword() {
    const { data, setData, post, processing, errors } = useForm({ email: '' });

    return (
        <main className="min-h-screen bg-page text-ink px-4 py-10">
            <h1 className="text-2xl font-semibold">Mot de passe oublié</h1>
            <form
                className="mt-6 grid max-w-md gap-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    post('/forgot-password');
                }}
            >
                <input
                    className="min-h-touch rounded-control border border-line px-3"
                    type="email"
                    value={data.email}
                    onChange={(e) => setData('email', e.target.value)}
                />
                {errors.email ? <span className="text-sm">{errors.email}</span> : null}
                <button className="min-h-touch rounded-control bg-brand text-white" disabled={processing} type="submit">
                    Envoyer le lien
                </button>
            </form>
        </main>
    );
}
