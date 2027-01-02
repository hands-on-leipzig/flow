import {storedChoice, type FrameChoice} from "./slideFrame";

export abstract class SlideContent {

    /** Own elements placed in the editor, as fabric JSON. */
    public background;

    // Settings of the frame, read by readFrameSettings()
    /** Empty means the default heading of the slide type. */
    public heading: string = '';
    public showSeasonLogo: FrameChoice = null;
    public showEventLogos: FrameChoice = null;
    public showQrCode: FrameChoice = null;

    public toJSON(): object {
        return {}
    }

    public fromJSON(){

    }

    protected frameFields(): object {
        return {
            heading: this.heading,
            showSeasonLogo: storedChoice(this.showSeasonLogo),
            showEventLogos: storedChoice(this.showEventLogos),
            showQrCode: storedChoice(this.showQrCode),
        };
    }
}
