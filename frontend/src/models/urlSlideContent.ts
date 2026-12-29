import {SlideContent} from "./slideContent";
import {websiteAddress} from "@/utils/website";

export class UrlSlideContent extends SlideContent {

    public url: string;

    constructor(data: object)  {
        super();
        Object.assign(this, data);
    }

    /** What the slide shows; empty if there is no usable address. */
    public get address(): string {
        return websiteAddress(this.url);
    }

    public toJSON(): object {
        return {
            type: "UrlSlideContent",
            background: this.background,
            url: this.url,
            ...this.frameFields(),
        };
    }
}
