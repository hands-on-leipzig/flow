import {SlideContent} from "./slideContent";
import {readResultTableColors} from "./resultTableColors";

export type FutureGameRound = { round: number, label: string };

export type FutureGameTeam = {
    id: number,
    number?: string | number | null,
    name: string,
    points: (number | null)[],
    average: number,
    rank: number,
};

export class FutureGameSlideContent extends SlideContent {

    public backgroundImageUrl: string;
    public teamsPerPage: number = 8;
    public secondsPerPage: number = 15;
    public textColor: string;
    public tableBackgroundColor: string;
    public tableBorderColor: string;

    constructor(data: object) {
        super();
        Object.assign(this, data, readResultTableColors(data));
    }

    public toJSON(): object {
        return {
            type: "FutureGameSlideContent",
            backgroundImageUrl: this.backgroundImageUrl,
            teamsPerPage: this.teamsPerPage,
            secondsPerPage: this.secondsPerPage,
            textColor: this.textColor,
            tableBackgroundColor: this.tableBackgroundColor,
            tableBorderColor: this.tableBorderColor,
            background: this.background,
            ...this.frameFields(),
        };
    }
}
