import { Link, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import Icon from '@/components/Icon';
import { Button } from '@/components/ui/Button';
import { Check } from '@/components/ui/Fields';
import { Modal } from '@/components/ui/Overlay';
import {
    acceptAllCookies,
    getStoredConsent,
    needsConsentPrompt,
    openCookieSettings,
    registerCookieSettingsOpener,
    rejectOptionalCookies,
    saveCookieConsent,
    subscribeCookieConsent,
} from '@/lib/cookie-consent';
import type { SharedProps } from '@/lib/types';

function consentVersion(props: SharedProps): string {
    // На страницах ошибок общих данных может не быть: без проверок вся страница становится пустой.
    return props.legal?.consent_version ?? props.app?.consent_version ?? '1';
}

export function CookieConsentHost() {
    const page = usePage<SharedProps>();
    const version = consentVersion(page.props);
    const [banner, setBanner] = useState(false);
    const [settings, setSettings] = useState(false);
    const [functional, setFunctional] = useState(false);
    const [analytics, setAnalytics] = useState(false);

    const syncBanner = () => setBanner(needsConsentPrompt(version));

    useEffect(() => {
        syncBanner();
        return subscribeCookieConsent(syncBanner);
    }, [version]);

    useEffect(() => {
        const open = () => {
            const stored = getStoredConsent();
            setFunctional(stored?.functional ?? false);
            setAnalytics(stored?.analytics ?? false);
            setSettings(true);
            setBanner(false);
        };
        registerCookieSettingsOpener(open);
        return () => registerCookieSettingsOpener(() => {});
    }, [version]);

    const closeSettings = () => {
        setSettings(false);
        syncBanner();
    };

    return (
        <>
            {banner ? (
                <div className="cookie" role="dialog" aria-modal="true" aria-labelledby="cookie-banner-title" aria-describedby="cookie-banner-desc">
                    <Icon name="cookie" size={24} aria-hidden />
                    <div className="cookie__body">
                        <p id="cookie-banner-title" className="cookie__title">
                            Настройки cookie
                        </p>
                        <p id="cookie-banner-desc" className="text-sm text-muted">
                            Необходимые cookie нужны для входа, города и безопасности. Функциональные запоминают удобства интерфейса. Аналитические помогают улучшать сервис.{' '}
                            <Link href="/cookies" className="link">
                                Политика cookie
                            </Link>
                            .
                        </p>
                        <div className="cookie__actions">
                            <Button size="sm" onClick={() => acceptAllCookies(version)}>
                                Принять все
                            </Button>
                            <Button size="sm" variant="outline" onClick={() => rejectOptionalCookies(version)}>
                                Отклонить необязательные
                            </Button>
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => {
                                    setFunctional(false);
                                    setAnalytics(false);
                                    setSettings(true);
                                    setBanner(false);
                                }}
                            >
                                Настроить
                            </Button>
                        </div>
                    </div>
                </div>
            ) : null}
            <Modal
                open={settings}
                onClose={closeSettings}
                title="Настройки cookie"
                footer={
                    <div className="row row--wrap cookie-dialog__footer">
                        <Button
                            type="button"
                            onClick={() => {
                                saveCookieConsent({ version, functional, analytics });
                                closeSettings();
                            }}
                        >
                            Сохранить
                        </Button>
                        <Button type="button" variant="outline" onClick={closeSettings}>
                            Отмена
                        </Button>
                    </div>
                }
            >
                <p className="text-sm text-muted">
                    Подробнее — в{' '}
                    <Link href="/cookies" className="link">
                        политике cookie
                    </Link>
                    .
                </p>
                <div className="stack" style={{ marginTop: 16 }}>
                    <p className="text-sm">
                        <strong>Необходимые</strong> — всегда включены (сессия, город, безопасность).
                    </p>
                    <Check label="Функциональные (запоминание настроек интерфейса)" checked={functional} onChange={(e) => setFunctional(e.target.checked)} />
                    <Check label="Аналитические (Яндекс.Метрика и события на сайте)" checked={analytics} onChange={(e) => setAnalytics(e.target.checked)} />
                </div>
            </Modal>
        </>
    );
}

export function CookieSettingsButton({ className }: { className?: string }) {
    return (
        <button type="button" className={className ?? 'link'} onClick={() => openCookieSettings()}>
            Настройки cookie
        </button>
    );
}