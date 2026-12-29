import {SlideContent} from "./slideContent";

/** Slides that show data of the event as it is: welcome, numbers of teams, QR codes, surveys and partners. */
export class EventSlideContent extends SlideContent {

    /** Only for the numbers of teams; null means all programs. */
    public programs: number[] | null;

    /** Only for the partners. The server adds them; they are not stored with the slide. */
    public readonly logos: string[];

    constructor(private readonly slideType: string, data: {background?: object, programs?: unknown, logos?: string[]}) {
        super();
        this.background = data.background;
        this.logos = data.logos ?? [];
        this.programs = Array.isArray(data.programs) ? data.programs.map(Number).filter((id) => id > 0) : null;
    }

    public toJSON(): object {
        return {
            type: this.slideType,
            ...this.frameFields(),
            background: this.background,
            ...(this.programs ? {programs: this.programs} : {}),
        };
    }
}
