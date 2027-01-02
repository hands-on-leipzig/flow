import axios from "axios";
import {programId, type EventProgramRef} from "@/utils/eventPrograms";

export type TeamLaneTeam = {
    ref?: string | null;
    name?: string | null;
    organization?: string | null;
    location?: string | null;
    /** Two Explore groups on one day: 1 morning, 2 afternoon. Missing otherwise. */
    explore_group?: 1 | 2 | null;
};

export type TeamLane = {
    program_id?: number | string | null;
    name?: string | null;
    teams?: TeamLaneTeam[] | null;
};

export async function loadTeamLanes(eventId: number): Promise<TeamLane[]> {
    const {data} = await axios.get(`/events/${eventId}/team-lanes`);
    const lanes = data?.lanes;
    return Array.isArray(lanes) ? lanes : [];
}

export async function loadEventPrograms(eventId: number): Promise<EventProgramRef[]> {
    const {data} = await axios.get(`/events/public/${eventId}`);
    return Array.isArray(data?.programs) ? data.programs : [];
}

export type Point = {lat: number, lon: number};

export async function loadVenuePoint(eventId: number): Promise<Point & {country?: string} | null> {
    try {
        const {data} = await axios.get(`/publish/public-information/${eventId}`);
        const address = String(data?.address ?? '').trim();
        if (address === '') {
            return null;
        }
        const point = await axios.get('/geocode', {
            params: {address, country: data?.country || undefined},
        });
        const lat = Number(point.data?.lat);
        const lon = Number(point.data?.lon);
        if (!Number.isFinite(lat) || !Number.isFinite(lon)) {
            return null;
        }
        return {lat, lon, country: data?.country || undefined};
    } catch (e) {
        console.error(e);
        return null;
    }
}

export type CityCoordinates = {
    points: Record<string, Point>,
    missing: string[],
};

/** Of several places with the same name, the one near the event counts. */
export async function loadCityCoordinates(cities: string[], venue: Point & {country?: string} | null): Promise<CityCoordinates> {
    if (cities.length === 0) {
        return {points: {}, missing: []};
    }
    const {data} = await axios.post('/geocode-cities', {
        cities,
        near: venue ? {lat: venue.lat, lon: venue.lon} : undefined,
        country: venue?.country,
    });
    const rows = data?.cities;
    const missing = data?.missing;
    return {
        points: rows && typeof rows === 'object' ? rows : {},
        missing: Array.isArray(missing) ? missing.filter((city) => typeof city === 'string') : [],
    };
}

export function selectedLanes(lanes: TeamLane[], programs: number[] | null): TeamLane[] {
    if (programs == null) {
        return lanes;
    }
    const selected = new Set(programs);
    return lanes.filter((lane) => selected.has(Number(lane.program_id)));
}

export function programForLane(lane: TeamLane, rows: EventProgramRef[]): EventProgramRef {
    const id = Number(lane.program_id);
    const match = rows.find((row) => programId(row) === id);
    if (match) {
        return match;
    }
    return {
        first_program: id,
        name: lane.name,
        display_name: lane.name,
    };
}
