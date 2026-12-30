import {SlideContent} from "./slideContent";

/** Shown as long as the organiser has not entered a text. */
export const DEFAULT_HOST_TEXT = 'Schön, dass ihr da seid! Danke an alle, die diesen Tag möglich machen.';

type LiveContent = {logo: string | null, photo: string | null, qrcode: string | null};

/** Who hosts the event. Everything but the name is optional. */
export class HostSlideContent extends SlideContent {

    public name: string;
    /** Empty means the default text. */
    public text: string;
    public logoId: number | null;
    public photoId: number | null;
    public website: string;
    /** Images for the ids and the website. The server adds them; they are not stored with the slide. */
    public readonly live: LiveContent;

    constructor(data: {background?: object, name?: string, text?: string, logoId?: unknown, photoId?: unknown, website?: string, live?: LiveContent}) {
        super();
        this.background = data.background;
        this.name = data.name ?? '';
        this.text = data.text ?? '';
        this.logoId = Number(data.logoId) || null;
        this.photoId = Number(data.photoId) || null;
        this.website = data.website ?? '';
        this.live = data.live ?? {logo: null, photo: null, qrcode: null};
    }

    public toJSON(): object {
        return {
            type: "HostSlideContent",
            ...this.frameFields(),
            background: this.background,
            name: this.name,
            text: this.text,
            logoId: this.logoId,
            photoId: this.photoId,
            website: this.website,
        };
    }
}
