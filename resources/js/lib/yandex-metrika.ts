let loading: Promise<void> | null = null;
let inited = false;

function counterId(): number | null {
    const id = window.ymCounterId;
    return typeof id === 'number' && id > 0 ? id : null;
}

function loadTagScript(): Promise<void> {
    if (typeof window === 'undefined') return Promise.resolve();
    if (window.ym) return Promise.resolve();
    if (loading) return loading;

    loading = new Promise<void>((resolve) => {
        const src = 'https://mc.yandex.ru/metrika/tag.js';
        for (let j = 0; j < document.scripts.length; j += 1) {
            if (document.scripts[j]?.src === src) {
                resolve();
                return;
            }
        }
        type YmFn = ((...args: unknown[]) => void) & { a?: unknown[]; l?: number };
        const ym: YmFn = ((...args: unknown[]) => {
            (ym.a = ym.a ?? []).push(args);
        }) as YmFn;
        ym.l = Date.now();
        window.ym = ym;
        const k = document.createElement('script');
        const a = document.getElementsByTagName('script')[0];
        k.async = true;
        k.src = src;
        k.onload = () => resolve();
        k.onerror = () => resolve();
        a?.parentNode?.insertBefore(k, a);
    });

    return loading;
}

export async function ensureYandexMetrika(): Promise<void> {
    if (typeof window === 'undefined' || inited) return;
    const id = counterId();
    if (!id) return;
    await loadTagScript();
    if (!window.ym || inited) return;
    window.ym(id, 'init', {
        defer: true,
        clickmap: true,
        trackLinks: true,
        accurateTrackBounce: true,
        webvisor: Boolean(window.ymWebvisor),
    });
    inited = true;
}