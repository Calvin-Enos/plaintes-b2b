import { useForm } from '@inertiajs/react';

export default function ResetPassword({ token, email }) {
    const { data, setData, post, processing, errors } = useForm({
        token: token ?? '',
        email: email ?? '',
        password: '',
        password_confirmation: '',
    });

    return (
        <main className="min-h-screen bg-page text-ink px-4 py-10">
            <h1 className="text-2xl font-semibold">Réinitialiser le mot de passe</h1>
            <form
                className="mt-6 grid max-w-md gap-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    post('/reset-password');
                }}
            >
                <input
                    className="min-h-touch rounded-control border border-line px-3"
                    type="email"
                    value={data.email}
                    onChange={(e) => setData('email', e.target.value)}
                />
                <input
                    className="min-h-touch rounded-control border border-line px-3"
                    type="password"
                    value={data.password}
                    onChange={(e) => setData('password', e.target.value)}
                />
                <input
                    className="min-h-touch rounded-control border border-line px-3"
                    type="password"
                    value={data.password_confirmation}
                    onChange={(e) => setData('password_confirmation', e.target.value)}
                />
                {errors.email ? <span className="text-sm">{errors.email}</span> : null}
                {errors.password ? <span className="text-sm">{errors.password}</span> : null}
                <button className="min-h-touch rounded-control bg-brand text-white" disabled={processing} type="submit">
                    Enregistrer
                </button>
            </form>
        </main>
    );
}
