import {SlideContent} from "./slideContent";

/** Slides that show data of the event as it is: welcome, season, numbers of teams, QR codes, surveys and partners. */
export class EventSlideContent extends SlideContent {

    /** Only for the numbers of teams; null means all programs. */
    public programs: number[] | null;

    /** Only for the partners: ids of the logos that are switched off on this slide. */
    public hiddenLogos: number[];

    /** Only for the partners. The server adds them; they are not stored with the slide. */
    public readonly logos: string[];

    /** Name of the season, only for the slide about it. Added by the server like the logos. */
    public readonly season: string;

    constructor(private readonly slideType: string, data: {background?: object, programs?: unknown, hiddenLogos?: unknown, logos?: string[], season?: string | null}) {
        super();
        this.background = data.background;
        this.hiddenLogos = Array.isArray(data.hiddenLogos) ? data.hiddenLogos.map(Number) : [];
        this.logos = data.logos ?? [];
        this.season = data.season ?? '';
        this.programs = Array.isArray(data.programs) ? data.programs.map(Number).filter((id) => id > 0) : null;
    }

    public toJSON(): object {
        return {
            type: this.slideType,
            ...this.frameFields(),
            background: this.background,
            ...(this.programs ? {programs: this.programs} : {}),
            ...(this.hiddenLogos.length ? {hiddenLogos: this.hiddenLogos} : {}),
        };
    }
}
