export function Button({
    children,
    variant = 'primary',
    className = '',
    type = 'button',
    ...props
}) {
    const styles = {
        primary: 'bg-brand text-brand-on hover:bg-brand-hover',
        secondary: 'border border-line bg-card text-ink hover:bg-page',
        ghost: 'bg-transparent text-brand hover:bg-page',
        danger: 'border border-[#8F1D1D] bg-card text-[#8F1D1D] hover:bg-[#FDECEC]',
        ethics: 'bg-ethics text-white hover:opacity-95',
    };

    return (
        <button
            type={type}
            className={`inline-flex min-h-touch items-center justify-center rounded-control px-4 text-sm font-semibold disabled:cursor-not-allowed disabled:opacity-60 ${styles[variant]} ${className}`}
            {...props}
        >
            {children}
        </button>
    );
}

export function Card({ children, className = '' }) {
    return (
        <section className={`rounded-card border border-line bg-card p-4 shadow-sm ${className}`}>
            {children}
        </section>
    );
}

export function Field({ id, label, hint, error, children }) {
    return (
        <div className="grid gap-1.5">
            <label htmlFor={id} className="text-sm font-semibold text-ink">
                {label}
            </label>
            {children}
            {hint ? <p className="text-sm text-muted">{hint}</p> : null}
            {error ? (
                <p id={`${id}-error`} className="text-sm font-medium text-[#8F1D1D]" role="alert">
                    {error}
                </p>
            ) : null}
        </div>
    );
}

export const controlClass =
    'min-h-touch w-full rounded-control border border-line bg-card px-3 text-ink placeholder:text-muted';

export function Banner({ tone = 'info', children }) {
    const tones = {
        info: 'border-line bg-page text-ink',
        error: 'border-[#8F1D1D] bg-[#FDECEC] text-[#8F1D1D]',
        success: 'border-[#1D5E3A] bg-[#E6F4EC] text-[#1D5E3A]',
        ethics: 'border-ethics bg-ethics-soft text-ethics',
    };

    return (
        <div className={`rounded-control border px-3 py-2 text-sm ${tones[tone]}`} role={tone === 'error' ? 'alert' : 'status'}>
            {children}
        </div>
    );
}

export function EmptyState({ title, children }) {
    return (
        <div className="rounded-card border border-dashed border-line bg-page px-4 py-8 text-center">
            <p className="font-semibold text-ink">{title}</p>
            {children ? <div className="mt-2 text-sm text-muted">{children}</div> : null}
        </div>
    );
}

export function Spinner({ label = 'Chargement en cours' }) {
    return (
        <div className="flex items-center gap-3 text-sm text-muted" role="status" aria-live="polite">
            <span className="inline-block size-5 animate-spin rounded-full border-2 border-line border-t-brand" aria-hidden="true" />
            <span>{label}</span>
        </div>
    );
}

export function Badge({ bg, fg, children }) {
    return (
        <span
            className="inline-flex items-center rounded-badge px-2 py-0.5 text-xs font-semibold"
            style={{ background: bg, color: fg }}
        >
            {children}
        </span>
    );
}

export function SkipLink() {
    return (
        <a className="skip-link" href="#contenu">
            Aller au contenu
        </a>
    );
}
