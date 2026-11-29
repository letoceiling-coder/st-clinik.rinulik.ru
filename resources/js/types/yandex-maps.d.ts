type LngLat = [number, number];

interface YandexMapInstance {
    addChild(child: unknown): unknown;
    setLocation(location: { center?: LngLat; zoom?: number; bounds?: [LngLat, LngLat] }): void;
    destroy(): void;
}

interface YandexMaps3Theme {
    YMapZoomControl?: new (props?: object) => unknown;
    YMapGeolocationControl?: new (props?: object) => unknown;
}

interface YandexMaps3 {
    ready: Promise<void>;
    YMap: new (element: HTMLElement, props: { location: { center: LngLat; zoom: number } }) => YandexMapInstance;
    YMapDefaultSchemeLayer: new (props?: object) => unknown;
    YMapDefaultFeaturesLayer: new (props?: object) => unknown;
    YMapMarker: new (props: { coordinates: LngLat }, element: HTMLElement) => unknown;
    YMapControls: new (props: { position: string }) => { addChild(child: unknown): unknown };
    import(moduleName: string): Promise<YandexMaps3Theme>;
}

interface Window {
    ymaps3?: YandexMaps3;
}
