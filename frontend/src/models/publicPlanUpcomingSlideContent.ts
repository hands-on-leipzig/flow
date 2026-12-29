import {AbstractPublicPlanSlideContent} from "./abstractPublicPlanSlideContent";

export class PublicPlanUpcomingSlideContent extends AbstractPublicPlanSlideContent {

    /** Older slides that showed only the running or only the coming activities keep that. */
    public window: 'upcoming' | 'now' | 'next' = 'upcoming';

    constructor(data: object) {
        super(data);
        Object.assign(this, data);
    }

    public toJSON(): object {
        return {
            type: 'PublicPlanUpcomingSlideContent',
            planId: this.planId,
            window: this.window,
            interval: this.interval,
            ...this.audienceFields(),
            room: this.room,
            background: this.background,
            ...this.frameFields(),
        };
    }
}
