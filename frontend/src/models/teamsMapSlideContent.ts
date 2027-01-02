import {SlideContent} from "./slideContent";

/** How the teams are shown: names on the map, numbers with a list, or one region after the other. */
export const TEAMS_MAP_VIEWS = [
    {id: 'labels', label: 'Schilder', hint: 'Die Teamnamen stehen direkt auf der Karte. Bei sehr vielen Teams passen nicht alle, dann besser „Karte mit Liste“.'},
    {id: 'list', label: 'Karte mit Liste', hint: 'Nummern auf der Karte, daneben alle Teams nach Ort.'},
    {id: 'tour', label: 'Rundfahrt', hint: 'Erst die Übersicht mit einem Kreis je Gegend, dann nacheinander die einzelnen Gegenden.'},
] as const;

export type TeamsMapView = typeof TEAMS_MAP_VIEWS[number]['id'];

export class TeamsMapSlideContent extends SlideContent {

    public programs: number[] | null = null;
    public view: TeamsMapView = 'labels';

    constructor(data: object) {
        super();
        const hasPrograms = Object.prototype.hasOwnProperty.call(data, 'programs');
        Object.assign(this, data);
        this.programs = hasPrograms ? positiveProgramIds((data as {programs?: unknown}).programs) : null;
        if (!TEAMS_MAP_VIEWS.some(({id}) => id === this.view)) this.view = 'labels';
    }

    public toJSON(): object {
        const json: {type: string; background: object; view: TeamsMapView; programs?: number[]} = {
            type: "TeamsMapSlideContent",
            ...this.frameFields(),
            background: this.background,
            view: this.view,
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
