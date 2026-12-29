import {AbstractPublicPlanSlideContent} from "./abstractPublicPlanSlideContent";

export class PublicPlanUpcomingSlideContent extends AbstractPublicPlanSlideContent {

    constructor(data: object) {
        super(data);
        Object.assign(this, data);
    }

    public toJSON(): object {
        return {
            type: 'PublicPlanUpcomingSlideContent',
            planId: this.planId,
            interval: this.interval,
            ...this.audienceFields(),
            room: this.room,
            background: this.background,
            ...this.frameFields(),
        };
    }
}
