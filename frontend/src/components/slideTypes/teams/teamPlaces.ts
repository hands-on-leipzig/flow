import {onMounted, onUnmounted, shallowRef} from "vue";
import {programLogoAlt, programLogoSrc} from "@/utils/images";
import {
    loadCityCoordinates,
    loadEventPrograms,
    loadTeamLanes,
    loadVenuePoint,
    programForLane,
    selectedLanes,
    type Point,
} from "./teamLanes";

export type MapTeam = {name: string, logo: string, logoAlt: string};

/** A town with its teams. The point is missing as long as the town is searched, and for good if it is not found. */
export type Town = {name: string, teams: MapTeam[], point: Point | null, searching: boolean};

export type Place = Town & {point: Point};

export type TeamPlaces = {
    /** In alphabetical order. */
    towns: Town[],
    /** Teams without a town. */
    homeless: MapTeam[],
    venue: Point | null,
    /** Some towns are still searched, but not right now: the map service takes few questions. */
    waiting: boolean,
};

// The backend answers as many towns as its rate limit allows and reports the
// rest, so a big event fills the map over a few rounds instead of timing out.
const MAX_ROUNDS = 12;
const REFRESH_MS = 5 * 60 * 1000;
/** When towns are left, because others are searching or the map service has a break. */
const RETRY_MS = 60 * 1000;

/** The teams of the event by town. After an error the last data stays. */
export function useTeamPlaces(eventId: number, programs: () => number[] | null, preview: boolean) {
    const places = shallowRef<TeamPlaces | null>(null);
    const points: Record<string, Point> = {};
    let venue: Awaited<ReturnType<typeof loadVenuePoint>> = null;
    let loadNo = 0;
    let retry: ReturnType<typeof setTimeout> | undefined;

    async function load() {
        const no = ++loadNo;
        clearTimeout(retry);
        const venueSearch = loadVenuePoint(eventId);
        const [lanes, programRows] = await Promise.all([loadTeamLanes(eventId), loadEventPrograms(eventId)]);
        if (no !== loadNo) return;

        const byTown = new Map<string, MapTeam[]>();
        for (const lane of selectedLanes(lanes, programs())) {
            const program = programForLane(lane, programRows);
            for (const team of lane.teams ?? []) {
                const town = String(team?.location ?? '').trim();
                const entry = {name: String(team?.name ?? '').trim() || '–', logo: programLogoSrc(program), logoAlt: programLogoAlt(program)};
                byTown.set(town, [...byTown.get(town) ?? [], entry]);
            }
        }
        const homeless = byTown.get('') ?? [];
        byTown.delete('');
        const names = [...byTown.keys()].sort((a, b) => a.localeCompare(b, 'de'));

        const show = (pending: string[], waiting = false) => {
            places.value = {
                towns: names.map((name) => ({
                    name,
                    teams: byTown.get(name)!,
                    point: points[name] ?? null,
                    searching: !points[name] && pending.includes(name),
                })),
                homeless,
                venue,
                waiting,
            };
        };

        let pending = names.filter((name) => !points[name]);
        show(pending);
        // The search for the venue can take seconds; the teams do not wait for it, but the towns do.
        const foundVenue = await venueSearch;
        if (no !== loadNo) return;
        venue = foundVenue ?? venue;
        show(pending);
        for (let round = 0; round < MAX_ROUNDS && pending.length > 0; round++) {
            const resolved = await loadCityCoordinates(pending, venue);
            if (no !== loadNo) return;
            Object.assign(points, resolved.points);
            const stuck = resolved.missing.length === pending.length;
            pending = resolved.missing;
            show(pending);
            if (stuck) break;
        }
        show(pending, pending.length > 0);
        if (pending.length) retry = setTimeout(reload, RETRY_MS);
    }

    const reload = () => load().catch((e) => {
        console.error('Teams for the map could not be loaded:', e);
        const last = places.value;
        if (last) places.value = {...last, towns: last.towns.map((town) => ({...town, searching: false})), waiting: false};
    });

    let timer: ReturnType<typeof setInterval> | undefined;
    onMounted(() => {
        reload();
        if (!preview) timer = setInterval(reload, REFRESH_MS);
    });
    onUnmounted(() => {
        loadNo++;
        clearInterval(timer);
        clearTimeout(retry);
    });

    return places;
}

/** Instead of the map, as long as there is nothing to show on it. */
export const emptyMapText = ({towns}: TeamPlaces) =>
    towns.some(({searching}) => searching) ? 'Die Orte werden gesucht …' : 'Noch kein Ort auf der Karte';

export const isPlace = (town: Town): town is Place => town.point !== null;

export function distanceKm(a: Point, b: Point): number {
    const rad = Math.PI / 180;
    const h = Math.sin((b.lat - a.lat) * rad / 2) ** 2
        + Math.cos(a.lat * rad) * Math.cos(b.lat * rad) * Math.sin((b.lon - a.lon) * rad / 2) ** 2;
    return 12742 * Math.asin(Math.min(1, Math.sqrt(h)));
}

/** Position on the map (Mercator), in degrees of longitude. */
function onMap({lat, lon}: Point) {
    return {x: lon, y: Math.log(Math.tan(Math.PI / 4 + lat * Math.PI / 360)) * 180 / Math.PI};
}

const median = (values: number[]) => [...values].sort((a, b) => a - b)[Math.floor(values.length / 2)];

/** A map is about twice as wide as high. */
const MAP_ASPECT = 2;

function span(points: Point[]): number {
    const xs = points.map((point) => onMap(point).x);
    const ys = points.map((point) => onMap(point).y);
    return Math.max(Math.max(...xs) - Math.min(...xs), (Math.max(...ys) - Math.min(...ys)) * MAP_ASPECT);
}

/** A map may become this much closer before a town is left outside. */
const FAR_GAIN = 2;
/** Most teams that may be left outside. */
const FAR_SHARE = 0.15;

/** Takes out the few towns that would make the map small for everybody else. */
export function splitFar(places: Place[], venue: Point | null): {near: Place[], far: Place[]} {
    const points = (list: Place[]) => [...list.map((place) => place.point), ...venue ? [venue] : []];
    const all = points(places);
    if (places.length < 3) return {near: places, far: []};

    const middle = {lat: median(all.map(({lat}) => lat)), lon: median(all.map(({lon}) => lon))};
    const byDistance = [...places].sort((a, b) => distanceKm(a.point, middle) - distanceKm(b.point, middle));
    const teams = (list: Place[]) => list.reduce((sum, place) => sum + place.teams.length, 0);
    const most = Math.max(1, teams(places) * FAR_SHARE);

    let cut = places.length;
    for (let index = places.length - 1; index >= 2 && teams(byDistance.slice(index)) <= most; index--) {
        if (span(points(byDistance.slice(0, index))) * FAR_GAIN <= span(points(byDistance.slice(0, cut)))) cut = index;
    }
    const far = new Set(byDistance.slice(cut));
    return {near: places.filter((place) => !far.has(place)), far: places.filter((place) => far.has(place))};
}

/** So much is easy to read together. */
const REGION_TOWNS = 5;
const REGION_TEAMS = 16;

/** Towns that are shown together on a tour, each group small enough to read. */
export function regions(places: Place[]): Place[][] {
    const teams = places.reduce((sum, place) => sum + place.teams.length, 0);
    if (places.length < 2 || places.length <= REGION_TOWNS && teams <= REGION_TEAMS) return places.length ? [places] : [];

    const positions = places.map((place) => ({place, ...onMap(place.point)}));
    const width = (axis: 'x' | 'y') => Math.max(...positions.map((p) => p[axis])) - Math.min(...positions.map((p) => p[axis]));
    const axis = width('x') >= width('y') ? 'x' : 'y';
    positions.sort((a, b) => a[axis] - b[axis]);

    // The widest gap, but rather in the middle than a single town at the edge.
    let best = 1;
    let bestScore = -1;
    for (let index = 1; index < positions.length; index++) {
        const score = (positions[index][axis] - positions[index - 1][axis]) * Math.min(index, positions.length - index) ** 2;
        if (score > bestScore) [best, bestScore] = [index, score];
    }
    const sorted = positions.map(({place}) => place);
    return [...regions(sorted.slice(0, best)), ...regions(sorted.slice(best))];
}
