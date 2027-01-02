import {SlideContent} from "./slideContent";
import {readFrameSettings} from "./slideFrame";
import {ImageSlideContent} from "./imageSlideContent";
import {RobotGameSlideContent} from "./robotGameSlideContent";
import {FutureGameSlideContent} from "./futureGameSlideContent";
import {UrlSlideContent} from "./urlSlideContent";
import {FabricSlideContent} from "./fabricSlideContent";
import {PublicPlanUpcomingSlideContent} from './publicPlanUpcomingSlideContent';
import {TeamsMapSlideContent} from "./teamsMapSlideContent";
import {TeamsTableSlideContent} from "./teamsTableSlideContent";
import {PublicPlanNextEventSlideContent} from "./publicPlanNextEventSlideContent";
import {EventSlideContent} from "./eventSlideContent";
import {PhotosSlideContent} from "./photosSlideContent";
import {HostSlideContent} from "./hostSlideContent";
import {seasonText} from "./seasonTexts";

/** Templates that no longer exist: their slides become "Jetzt und gleich" with the part they showed. */
const REPLACED_TYPES: Record<string, { window: string, heading: string }> = {
    PublicPlanSlideContent: {window: 'now', heading: 'Aktuell läuft'},
    PublicPlanNextSlideContent: {window: 'next', heading: 'Als Nächstes'},
};

export class Slide {

    public id: number;
    public name: string;
    public type: string;
    public content: SlideContent;
    public active: number = 1; // 0 or 1
    public transition_time: number = 0; // in seconds, 0 means default slideshow time

    constructor(data: any, content: SlideContent) {
        Object.assign(this, data);
        this.content = content;
    }

    public static fromObject(obj: any): Slide {
        const replaced = REPLACED_TYPES[obj.type];
        const data = replaced ? {...obj, type: 'PublicPlanUpcomingSlideContent'} : obj;
        let content: SlideContent;

        if (data.content) {
            content = this.getContentFromType(data);
            if (replaced) {
                Object.assign(content, {window: replaced.window, heading: content.heading || replaced.heading});
            }
        }
        return new Slide(data, content);
    }

    private static getContentFromType(data: any): SlideContent {
        const stored = JSON.parse(data.content);
        const content = this.createContent(data.type, stored);
        return content && Object.assign(content, readFrameSettings(stored, data.type));
    }

    private static createContent(type: string, content: any): SlideContent {
        switch (type) {
            case "ImageSlideContent":
                return new ImageSlideContent(content);
            case "RobotGameSlideContent":
                return new RobotGameSlideContent(content);
            case "FutureGameSlideContent":
                return new FutureGameSlideContent(content);
            case "UrlSlideContent":
                return new UrlSlideContent(content);
            case "FabricSlideContent":
                return new FabricSlideContent(content);
            case "PublicPlanUpcomingSlideContent":
                return new PublicPlanUpcomingSlideContent(content);
            case "PublicPlanNextEventSlideContent":
                return new PublicPlanNextEventSlideContent(content);
            case "TeamsMapSlideContent":
                return new TeamsMapSlideContent(content);
            case "TeamsTableSlideContent":
                return new TeamsTableSlideContent(content);
            case "PhotosSlideContent":
                return new PhotosSlideContent(content);
            case "HostSlideContent":
                return new HostSlideContent(content);
            case "WelcomeSlideContent":
            case "SeasonSlideContent":
            case "AboutHotSlideContent":
            case "TeamNumbersSlideContent":
            case "QrPlanSlideContent":
            case "QrWifiSlideContent":
            case "SurveyTeamsSlideContent":
            case "SurveyCoachesSlideContent":
            case "PartnersSlideContent":
                return new EventSlideContent(type, content);
            default:
                console.error("Unknown slide content type: " + type);
                return null;
        }
    }

    public static createNewSlide(type: string): Slide {
        const content = Slide.getContentFromType({type, content: "{}"});
        if (type === 'FabricSlideContent') {
            // Older free slides have no logos unless switched on; new ones follow the slideshow like all others.
            Object.assign(content, {showSeasonLogo: null, showEventLogos: null, showQrCode: null});
        }
        return new Slide({type}, content);
    }
}

/** Says itself when the next slide follows: its display time only starts after everything was shown once. */
export function advancesByItself(slide: Slide): boolean {
    if (slide.content instanceof TeamsMapSlideContent) return slide.content.view !== 'labels';
    return ['RobotGameSlideContent', 'FutureGameSlideContent', 'TeamsTableSlideContent', 'PublicPlanUpcomingSlideContent', 'PhotosSlideContent']
        .includes(slide.type);
}

/** Shows teams, and the organiser can choose of which programs. */
export function showsTeams(slide: Slide | null | undefined): boolean {
    return ['TeamsTableSlideContent', 'TeamsMapSlideContent', 'TeamNumbersSlideContent'].includes(slide?.type ?? '');
}

/** What is missing if there is nothing to show; slideshows skip such a slide. */
export function missingContent(slide: Slide): string | null {
    if (slide.content instanceof UrlSlideContent && !slide.content.address) return 'Adresse fehlt';
    if (slide.content instanceof PhotosSlideContent && !slide.content.photos.length) return 'Keine Fotos';
    if (slide.type === 'PartnersSlideContent' && !(slide.content as EventSlideContent).logos.length) return 'Keine Logos';
    if (slide.content instanceof HostSlideContent && !slide.content.name.trim() && !slide.content.live.logo) return 'Name des Gastgebers fehlt';
    if (slide.type === 'SeasonSlideContent' && !seasonText((slide.content as EventSlideContent).season).length) return 'Noch kein Text zur Saison';
    return null;
}
