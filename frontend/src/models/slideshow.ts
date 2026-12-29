import {Slide} from "./slide";

export class Slideshow {
    id: number;
    name: string;
    slides: Slide[] | null;
    transition_time: number; // in seconds
    standard?: boolean | null; // created by FLOW, one per event

    constructor(data: any) {
        Object.assign(this, data)
    }
}

const DURATIONS = [5, 10, 15, 30, 60];

/** Display times to choose from, in seconds. Older times that are in use stay on offer until another one is chosen. */
export function durationChoices(...inUse: number[]): number[] {
  return [...new Set([...DURATIONS, ...inUse.filter((seconds) => seconds > 0)])].sort((a, b) => a - b);
}
