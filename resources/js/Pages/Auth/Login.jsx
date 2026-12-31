import { useForm } from '@inertiajs/react';

export default function Login() {
    const { data, setData, post, processing, errors } = useForm({
        slug: '',
        email: '',
        password: '',
        remember: false,
    });

    return (
        <main className="min-h-screen bg-page text-ink px-4 py-10">
            <h1 className="text-2xl font-semibold">Connexion back-office</h1>
            <p className="mt-2 text-sm text-muted">
                Connexion par entreprise (slug), e-mail et mot de passe.
            </p>
            <form
                className="mt-6 grid max-w-md gap-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    post('/login');
                }}
            >
                <label className="grid gap-1">
                    <span>Entreprise (slug)</span>
                    <input
                        className="min-h-touch rounded-control border border-line px-3"
                        type="text"
                        autoComplete="organization"
                        value={data.slug}
                        onChange={(e) => setData('slug', e.target.value)}
                    />
                    {errors.slug ? <span className="text-sm">{errors.slug}</span> : null}
                </label>
                <label className="grid gap-1">
                    <span>E-mail</span>
                    <input
                        className="min-h-touch rounded-control border border-line px-3"
                        type="email"
                        value={data.email}
                        onChange={(e) => setData('email', e.target.value)}
                    />
                    {errors.email ? <span className="text-sm">{errors.email}</span> : null}
                </label>
                <label className="grid gap-1">
                    <span>Mot de passe</span>
                    <input
                        className="min-h-touch rounded-control border border-line px-3"
                        type="password"
                        value={data.password}
                        onChange={(e) => setData('password', e.target.value)}
                    />
                    {errors.password ? <span className="text-sm">{errors.password}</span> : null}
                </label>
                <button className="min-h-touch rounded-control bg-brand text-white" disabled={processing} type="submit">
                    Se connecter
                </button>
            </form>
        </main>
    );
}
