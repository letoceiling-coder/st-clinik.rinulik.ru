import { router, usePage } from '@inertiajs/react';
import { useEffect, useId, useMemo, useRef, useState } from 'react';
import { cx } from '@/lib/format';
import type { SharedProps } from '@/lib/types';

export interface MapPoint {
    slug: string;
    name: string;
    lat: number;
    lng: number;
    address?: string | null;
}

let ymapsLoader: Promise<YandexMaps3> | null = null;

function loadYmaps(apiKey: string): Promise<YandexMaps3> {
    if (typeof window === 'undefined') {
        return Promise.reject(new Error('Yandex Maps is client-only'));
    }
    if (window.ymaps3) {
        return window.ymaps3.ready.then(() => window.ymaps3!);
    }
    if (!ymapsLoader) {
        ymapsLoader = new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = `https://api-maps.yandex.ru/v3/?apikey=${encodeURIComponent(apiKey)}&lang=ru_RU`;
            script.async = true;
            script.onload = () => {
                const api = window.ymaps3;
                if (!api) {
                    reject(new Error('Yandex Maps failed to load'));
                    return;
                }
                api.ready.then(() => resolve(api)).catch(reject);
            };
            script.onerror = () => reject(new Error('Yandex Maps script error'));
            document.head.appendChild(script);
        });
        ymapsLoader.catch(() => {
            ymapsLoader = null;
        });
    }

    return ymapsLoader;
}

export default function YandexMap({
    points,
    className,
    height,
    zoom = 11,
    activeSlug,
}: {
    points: MapPoint[];
    className?: string;
    height?: number;
    zoom?: number;
    activeSlug?: string | null;
}) {
    const mapId = useId().replace(/:/g, '');
    const hostRef = useRef<HTMLDivElement>(null);
    const mapRef = useRef<YandexMapInstance | null>(null);
    const { app } = usePage<SharedProps>().props;
    const apiKey = app.yandex_maps_key as string | undefined;
    const [error, setError] = useState<string | null>(null);
    const valid = useMemo(() => points.filter((p) => Number.isFinite(p.lat) && Number.isFinite(p.lng)), [points]);
    const pointsKey = useMemo(() => valid.map((p) => `${p.slug}:${p.lat}:${p.lng}`).join('|'), [valid]);

    useEffect(() => {
        if (!apiKey || valid.length === 0 || !hostRef.current) {
            return undefined;
        }

        let cancelled = false;
        let disposeFit: (() => void) | null = null;

        loadYmaps(apiKey)
            .then(async (ym) => {
                if (cancelled || !hostRef.current) {
                    return;
                }

                mapRef.current?.destroy();
                hostRef.current.innerHTML = '';

                const active = activeSlug ? valid.find((point) => point.slug === activeSlug) : undefined;
                const focus = active ?? valid[0];
                const center: [number, number] = [focus.lng, focus.lat];
                const map = new ym.YMap(hostRef.current, { location: { center, zoom } });
                mapRef.current = map;
                map.addChild(new ym.YMapDefaultSchemeLayer({}));
                map.addChild(new ym.YMapDefaultFeaturesLayer({}));

                valid.forEach((point) => {
                    const pin = document.createElement('button');
                    pin.type = 'button';
                    pin.className = cx('yandex-map__pin', point.slug === activeSlug && 'is-active');
                    pin.title = point.address ? `${point.name}, ${point.address}` : point.name;
                    pin.setAttribute('aria-label', point.name);
                    pin.addEventListener('click', () => {
                        router.visit(`/clinics/${point.slug}`);
                    });
                    map.addChild(new ym.YMapMarker({ coordinates: [point.lng, point.lat] }, pin));
                });

                try {
                    const theme = await ym.import('@yandex/ymaps3-default-ui-theme');
                    const controls = new ym.YMapControls({ position: 'right' });
                    if (theme.YMapZoomControl) {
                        controls.addChild(new theme.YMapZoomControl({}));
                    }
                    if (theme.YMapGeolocationControl) {
                        controls.addChild(new theme.YMapGeolocationControl({}));
                    }
                    map.addChild(controls);
                } catch {
                    // Карта остаётся рабочей без кнопок масштаба, если пакет контролов не загрузился.
                }

                const host = hostRef.current;
                const isVisible = (): boolean => host.offsetWidth > 0 && host.offsetHeight > 0;
                const applyView = (): void => {
                    if (valid.length > 1 && !activeSlug) {
                        const lngs = valid.map((point) => point.lng);
                        const lats = valid.map((point) => point.lat);
                        const minLng = Math.min(...lngs);
                        const maxLng = Math.max(...lngs);
                        const minLat = Math.min(...lats);
                        const maxLat = Math.max(...lats);
                        if (minLng === maxLng && minLat === maxLat) {
                            map.setLocation({ center: [minLng, minLat], zoom });
                            return;
                        }
                        map.setLocation({ bounds: [[minLng, minLat], [maxLng, maxLat]] });
                        return;
                    }
                    map.setLocation({ center, zoom });
                };

                let wasVisible = isVisible();
                if (wasVisible) {
                    applyView();
                }

                const onResize = (): void => {
                    const visible = isVisible();
                    if (visible && !wasVisible) {
                        applyView();
                    }
                    wasVisible = visible;
                };
                window.addEventListener('resize', onResize);
                const observer = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(onResize) : null;
                if (hostRef.current && observer) {
                    observer.observe(hostRef.current);
                }
                disposeFit = () => {
                    window.removeEventListener('resize', onResize);
                    observer?.disconnect();
                };
            })
            .catch(() => {
                if (!cancelled) {
                    setError('Не удалось загрузить карту');
                }
            });

        return () => {
            cancelled = true;
            disposeFit?.();
            mapRef.current?.destroy();
            mapRef.current = null;
        };
    }, [apiKey, pointsKey, valid, activeSlug, zoom]);

    const sizeStyle = height !== undefined ? { height } : undefined;

    if (!apiKey) {
        return (
            <div className={cx('yandex-map yandex-map--empty', className)} style={sizeStyle} role="note">
                <p className="text-sm text-muted">Карта временно недоступна</p>
            </div>
        );
    }

    if (valid.length === 0) {
        return (
            <div className={cx('yandex-map yandex-map--empty', className)} style={sizeStyle} role="note">
                <p className="text-sm text-muted">Нет клиник с координатами для отображения на карте</p>
            </div>
        );
    }

    if (error) {
        return (
            <div className={cx('yandex-map yandex-map--empty', className)} style={sizeStyle} role="note">
                <p className="text-sm text-muted">{error}</p>
            </div>
        );
    }

    return <div id={`yandex-map-${mapId}`} ref={hostRef} className={cx('yandex-map', className)} style={sizeStyle} aria-label="Карта клиник" />;
}
