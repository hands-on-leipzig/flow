import type {FrameSettings} from "./slideFrame";

export abstract class SlideContent {

    /** Own elements placed in the editor, as fabric JSON. */
    public background;

    // Settings of the frame, read by readFrameSettings()
    /** Empty means the default heading of the slide type. */
    public heading: string = '';
    public showSeasonLogo: boolean = false;
    public showEventLogos: boolean = false;

    public toJSON(): object {
        return {}
    }

    public fromJSON(){

    }

    protected frameFields(): FrameSettings {
        return {
            heading: this.heading,
            showSeasonLogo: this.showSeasonLogo,
            showEventLogos: this.showEventLogos,
        };
    }
}
