/** Версия схемы согласия и ключи хранения (синхронизировать с политикой cookie на сайте). */
export const COOKIE_CONSENT_STORAGE_KEY = 'stk.cookie.v2';
export const COOKIE_CONSENT_COOKIE = 'cookie_consent';
const COOKIE_MAX_AGE_SEC = 60 * 60 * 24 * 183;

export type CookieCategory = 'necessary' | 'functional' | 'analytics';

export type CookieConsentChoice = {
    version: string;
    decidedAt: string;
    necessary: true;
    functional: boolean;
    analytics: boolean;
};

const listeners = new Set<() => void>();
let settingsOpener: (() => void) | null = null;

function notify(): void {
    listeners.forEach((l) => l());
    window.dispatchEvent(new CustomEvent('stk:cookie-consent'));
}

export function subscribeCookieConsent(cb: () => void): () => void {
    listeners.add(cb);
    return () => listeners.delete(cb);
}

export function registerCookieSettingsOpener(opener: () => void): void {
    settingsOpener = opener;
}

export function openCookieSettings(): void {
    settingsOpener?.();
}

function readLocal(): CookieConsentChoice | null {
    try {
        const raw = localStorage.getItem(COOKIE_CONSENT_STORAGE_KEY);
        if (!raw) return null;
        const parsed = JSON.parse(raw) as CookieConsentChoice;
        if (!parsed || parsed.necessary !== true) return null;
        return parsed;
    } catch {
        return null;
    }
}

function readCookie(): CookieConsentChoice | null {
    try {
        const match = document.cookie.match(new RegExp(`(?:^|;\\s*)${COOKIE_CONSENT_COOKIE}=([^;]+)`));
        if (!match) return null;
        const parsed = JSON.parse(decodeURIComponent(match[1])) as CookieConsentChoice;
        if (!parsed || parsed.necessary !== true) return null;
        return parsed;
    } catch {
        return null;
    }
}

export function getStoredConsent(): CookieConsentChoice | null {
    if (typeof window === 'undefined') return null;
    return readLocal() ?? readCookie();
}

function persist(choice: CookieConsentChoice): void {
    try {
        localStorage.setItem(COOKIE_CONSENT_STORAGE_KEY, JSON.stringify(choice));
    } catch {
        /* ignore */
    }
    try {
        const payload = encodeURIComponent(JSON.stringify(choice));
        document.cookie = `${COOKIE_CONSENT_COOKIE}=${payload}; Max-Age=${COOKIE_MAX_AGE_SEC}; Path=/; SameSite=Lax${window.location.protocol === 'https:' ? '; Secure' : ''}`;
    } catch {
        /* ignore */
    }
}

export function hasConsentDecision(): boolean {
    return getStoredConsent() !== null;
}

export function hasAnalyticsConsent(): boolean {
    return getStoredConsent()?.analytics === true;
}

export function hasFunctionalConsent(): boolean {
    return getStoredConsent()?.functional === true;
}

function clearYmArtifacts(): void {
    try {
        sessionStorage.removeItem('st_analytics_sid');
    } catch {
        /* ignore */
    }
    try {
        // Метрика ставит cookie на домен сайта и выше, поэтому удаляем по всем вариантам Domain.
        const parts = window.location.hostname.split('.');
        const domains = parts.slice(0, -1).map((_, i) => `; Domain=.${parts.slice(i).join('.')}`);
        document.cookie.split(';').forEach((chunk) => {
            const name = chunk.split('=')[0]?.trim();
            if (name && name.startsWith('_ym')) {
                ['', ...domains].forEach((domain) => {
                    document.cookie = `${name}=; Max-Age=0; Path=/; SameSite=Lax${domain}`;
                });
            }
        });
    } catch {
        /* ignore */
    }
    try {
        Object.keys(localStorage).forEach((key) => {
            if (key.startsWith('_ym')) localStorage.removeItem(key);
        });
    } catch {
        /* ignore */
    }
}

function dropFunctionalOptional(): void {
    try {
        localStorage.removeItem('stk.catalog.view');
    } catch {
        /* ignore */
    }
}

export function purgeAnalyticsAndReload(): void {
    clearYmArtifacts();
    window.location.reload();
}

function applyFunctional(allowed: boolean): void {
    if (!allowed) dropFunctionalOptional();
}

export function saveCookieConsent(choice: Omit<CookieConsentChoice, 'necessary' | 'decidedAt'> & { decidedAt?: string }): void {
    const prev = getStoredConsent();
    const next: CookieConsentChoice = {
        version: choice.version,
        decidedAt: choice.decidedAt ?? new Date().toISOString(),
        necessary: true,
        functional: choice.functional,
        analytics: choice.analytics,
    };
    persist(next);
    applyFunctional(next.functional);
    if (prev?.analytics && !next.analytics) {
        purgeAnalyticsAndReload();
        return;
    }
    if (next.analytics) {
        import('./yandex-metrika').then(({ ensureYandexMetrika }) => ensureYandexMetrika());
    } else {
        clearYmArtifacts();
    }
    notify();
}

export function acceptAllCookies(version: string): void {
    saveCookieConsent({ version, functional: true, analytics: true });
}

export function rejectOptionalCookies(version: string): void {
    saveCookieConsent({ version, functional: false, analytics: false });
}

export function needsConsentPrompt(expectedVersion: string): boolean {
    const stored = getStoredConsent();
    if (!stored) return true;
    return stored.version !== expectedVersion;
}

export function bootstrapCookieConsent(): void {
    if (typeof window === 'undefined') return;
    const stored = getStoredConsent();
    if (!stored) return;
    applyFunctional(stored.functional);
    if (stored.analytics) {
        import('./yandex-metrika').then(({ ensureYandexMetrika }) => ensureYandexMetrika());
    } else {
        clearYmArtifacts();
    }
}