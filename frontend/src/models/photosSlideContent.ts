import {SlideContent} from "./slideContent";

export type SlidePhoto = {id: number, url: string};

/** Photos of the event, one by one or several at once. */
export class PhotosSlideContent extends SlideContent {

    public layout: 'single' | 'collage';
    /** The chosen photos; null means all, also those uploaded later. */
    public photoIds: number[] | null;
    /** What there is to show, newest first. The server adds it; it is not stored with the slide. */
    public readonly photos: SlidePhoto[];

    constructor(data: {background?: object, layout?: string, photoIds?: unknown, photos?: SlidePhoto[]}) {
        super();
        this.background = data.background;
        this.layout = data.layout === 'collage' ? 'collage' : 'single';
        this.photoIds = Array.isArray(data.photoIds) ? data.photoIds.map(Number) : null;
        this.photos = data.photos ?? [];
    }

    public toJSON(): object {
        return {
            type: "PhotosSlideContent",
            ...this.frameFields(),
            background: this.background,
            layout: this.layout,
            photoIds: this.photoIds,
        };
    }
}
