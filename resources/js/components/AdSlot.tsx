import { Link } from "@inertiajs/react";
import { useEffect, useMemo, useRef, useState } from "react";
import { cx } from "@/lib/format";
import {
    BANNER_SLOT_CAPACITY,
    bannerSpecForSlot,
    type BannerSlot,
} from "@/lib/banner-specs";

export interface AdBanner {
    id: number;
    title: string | null;
    clinic_name: string | null;
    image_url: string | null;
    click_url: string;
    impression_url: string;
    /** Токен ЕРИР из ОРД (маркировка рекламы). */
    erid?: string | null;
    /** Рекламодатель: юрлицо и ИНН. */
    advertiser?: string | null;
}

interface Props {
    banners: AdBanner[];
    label?: string;
    slot?: BannerSlot;
    /** Показывать демо-блоки, если активных баннеров нет. */
    demoWhenEmpty?: boolean;
}

function DemoBanner({ slot }: { slot: BannerSlot }) {
    const spec = bannerSpecForSlot(slot);
    const ratioLabel = slot === "home" ? "21:9" : "5:2";

    return (
        <Link
            href="/for-clinics"
            className="ad-slot__banner ad-slot__banner--demo"
        >
            <div className="ad-slot__media">
                <div className="ad-slot__demo">
                    <span className="ad-slot__demo-badge">Демо</span>
                    <strong className="ad-slot__demo-title">
                        Рекламное место для клиники
                    </strong>
                    <span className="ad-slot__demo-text">
                        {spec.placementLabel}
                    </span>
                    <span className="ad-slot__demo-size">
                        Формат {ratioLabel}
                    </span>
                </div>
            </div>
            <span className="ad-slot__meta">
                Разместите баннер в личном кабинете
                <span className="ad-slot__mark">Реклама</span>
            </span>
        </Link>
    );
}

const HOUSE_AD_MOBILE_QUERY = "(max-width: 640px)";

/** Собственная реклама МирКлиник: ролик «Здесь может быть ваша клиника», пока слот свободен. */
function HouseAd({ slot }: { slot: BannerSlot }) {
    const videoRef = useRef<HTMLVideoElement>(null);
    const [isMobile, setIsMobile] = useState(false);
    const spec = bannerSpecForSlot(slot);
    const base = `/videos/promo/${slot}`;

    useEffect(() => {
        const query = window.matchMedia(HOUSE_AD_MOBILE_QUERY);
        const sync = () => setIsMobile(query.matches);
        sync();
        query.addEventListener("change", sync);

        return () => query.removeEventListener("change", sync);
    }, []);

    useEffect(() => {
        const video = videoRef.current;
        if (!video) {
            return;
        }
        video.muted = true;
        if (window.matchMedia("(prefers-reduced-motion: reduce)").matches) {
            video.pause();

            return;
        }
        void video.play().catch(() => undefined);
    }, [isMobile]);

    const variant = isMobile ? `${base}-mobile` : base;

    return (
        <Link
            href="/for-clinics"
            className="ad-slot__banner ad-slot__banner--house"
        >
            <div className="ad-slot__media">
                <video
                    key={variant}
                    ref={videoRef}
                    className="ad-slot__video"
                    src={`${variant}.mp4`}
                    poster={`${variant}.webp`}
                    width={spec.outputWidth}
                    height={spec.outputHeight}
                    muted
                    loop
                    playsInline
                    autoPlay
                    preload="metadata"
                    aria-label="Здесь может быть ваша клиника. Реклама для стоматологий на МирКлиник."
                />
            </div>
            <span className="ad-slot__meta">
                Реклама для стоматологий на МирКлиник
                <span className="ad-slot__mark">Реклама</span>
            </span>
        </Link>
    );
}

export default function AdSlot({
    banners,
    label = "Реклама",
    slot = "home",
    demoWhenEmpty = false,
}: Props) {
    const tracked = useRef<Set<number>>(new Set());
    const hasBanners = banners.length > 0;
    const capacity = BANNER_SLOT_CAPACITY[slot];
    const baseItems = useMemo(
        () => slotItems(banners, capacity),
        [banners, capacity],
    );
    const [items, setItems] = useState(baseItems);

    useEffect(() => {
        setItems(shuffled(baseItems));
    }, [baseItems]);

    useEffect(() => {
        banners.forEach((b) => {
            if (tracked.current.has(b.id)) {
                return;
            }
            tracked.current.add(b.id);
            const img = new Image();
            img.src = b.impression_url;
        });
    }, [banners]);

    if (!hasBanners && demoWhenEmpty) {
        return (
            <section
                className={cx(
                    "ad-slot",
                    `ad-slot--${slot}`,
                    "ad-slot--demo-mode",
                )}
                aria-label={label}
            >
                <p className="ad-slot__label">{label}</p>
                <div className="ad-slot__grid">
                    {Array.from({ length: capacity }).map((_, i) => (
                        <DemoBanner key={`demo-${slot}-${i}`} slot={slot} />
                    ))}
                </div>
            </section>
        );
    }

    return (
        <section
            className={cx("ad-slot", `ad-slot--${slot}`)}
            aria-label={label}
        >
            <p className="ad-slot__label">{label}</p>
            <div className="ad-slot__grid">
                {items.map((item) =>
                    item.kind === "house" ? (
                        <HouseAd key="house" slot={slot} />
                    ) : (
                        <BannerLink
                            key={item.banner.id}
                            banner={item.banner}
                            slot={slot}
                        />
                    ),
                )}
            </div>
        </section>
    );
}

function BannerLink({
    banner: b,
    slot,
}: {
    banner: AdBanner;
    slot: BannerSlot;
}) {
    return (
        <a
            href={b.click_url}
            className="ad-slot__banner"
            target="_blank"
            rel="noopener sponsored"
        >
            <div className="ad-slot__media">
                {b.image_url ? (
                    <img
                        src={b.image_url}
                        alt={b.title ?? b.clinic_name ?? "Рекламный баннер"}
                        width={slot === "home" ? 1680 : 1200}
                        height={slot === "home" ? 720 : 480}
                        loading="lazy"
                        decoding="async"
                    />
                ) : null}
            </div>
            <span className="ad-slot__meta">
                {b.title ?? b.clinic_name}
                <span className="ad-slot__mark">Реклама</span>
            </span>
            {b.advertiser || b.erid ? (
                <span className="ad-slot__legal">
                    {[b.advertiser, b.erid ? `erid: ${b.erid}` : null]
                        .filter(Boolean)
                        .join(" · ")}
                </span>
            ) : null}
        </a>
    );
}

type SlotItem = { kind: "banner"; banner: AdBanner } | { kind: "house" };

/** Оплаченные баннеры и, если в слоте осталось место, один ролик МирКлиник. */
function slotItems(banners: AdBanner[], capacity: number): SlotItem[] {
    const items: SlotItem[] = banners.map((banner) => ({
        kind: "banner",
        banner,
    }));
    if (items.length < capacity) {
        items.push({ kind: "house" });
    }

    return items;
}

/** Случайный порядок; перемешиваем после гидрации, чтобы SSR-разметка совпала. */
function shuffled<T>(list: T[]): T[] {
    const copy = [...list];
    for (let i = copy.length - 1; i > 0; i--) {
        const j = Math.floor(Math.random() * (i + 1));
        [copy[i], copy[j]] = [copy[j]!, copy[i]!];
    }

    return copy;
}
