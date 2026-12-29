import {SlideContent} from "./slideContent";
import {readResultTableColors} from "./resultTableColors";

export class FutureGameSlideContent extends SlideContent {

    public backgroundImageUrl: string;
    public teamsPerPage: number = 8;
    public secondsPerPage: number = 15;
    public highlightColor: string = '#F78B1F';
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
            highlightColor: this.highlightColor,
            textColor: this.textColor,
            tableBackgroundColor: this.tableBackgroundColor,
            tableBorderColor: this.tableBorderColor,
            background: this.background,
            ...this.frameFields(),
        };
    }
}
