function csrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    if (meta?.content) {
        return meta.content;
    }

    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
}

export async function apiRequest(url, { method = 'GET', body, headers = {} } = {}) {
    const init = {
        method,
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': csrfToken(),
            ...headers,
        },
    };

    if (body instanceof FormData) {
        init.body = body;
    } else if (body !== undefined) {
        init.headers['Content-Type'] = 'application/json';
        init.body = JSON.stringify(body);
    }

    const response = await fetch(url, init);
    const contentType = response.headers.get('content-type') || '';
    const payload = contentType.includes('application/json') ? await response.json() : null;

    return { ok: response.ok, status: response.status, payload };
}

export function pendingMessage(payload, fallback) {
    if (payload?.code === 'NOT_IMPLEMENTED') {
        return 'Le traitement métier n\'est pas encore branché. L\'écran reste disponible pour la navigation.';
    }

    return payload?.message || fallback;
}
