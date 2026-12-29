import {SlideContent} from "./slideContent";

/** Slides that show data of the event as it is: welcome, numbers of teams, QR codes and surveys. */
export class EventSlideContent extends SlideContent {

    /** Only for the numbers of teams; null means all programs. */
    public programs: number[] | null;

    constructor(private readonly slideType: string, data: {background?: object, programs?: unknown}) {
        super();
        this.background = data.background;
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
