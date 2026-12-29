import {SlideContent} from "./slideContent";

export class TeamsTableSlideContent extends SlideContent {

    public programs: number[] | null = null;

    constructor(data: object) {
        super();
        const hasPrograms = Object.prototype.hasOwnProperty.call(data, 'programs');
        Object.assign(this, data);
        this.programs = hasPrograms ? positiveProgramIds((data as {programs?: unknown}).programs) : null;
    }

    public toJSON(): object {
        const json: {
            type: string;
            background: object;
            programs?: number[];
        } = {
            type: "TeamsTableSlideContent",
            ...this.frameFields(),
            background: this.background,
        };
        if (Array.isArray(this.programs)) {
            json.programs = this.programs;
        }
        return json;
    }
}

function positiveProgramIds(raw: unknown): number[] {
    if (!Array.isArray(raw)) {
        return [];
    }
    return raw
        .map((id) => Number(id))
        .filter((id) => Number.isInteger(id) && id > 0);
}
