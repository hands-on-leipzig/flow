import {slideElements} from "@/utils/slideElements";

export type FrameSettings = {
    heading: string
    showSeasonLogo: boolean
    showEventLogos: boolean
};

/** Slides with content from FLOW, and the heading they have unless another one is entered. */
const DEFAULT_HEADINGS: Record<string, string> = {
    WelcomeSlideContent: 'Herzlich willkommen',
    SeasonSlideContent: 'Die Saison',
    HostSlideContent: 'Euer Gastgeber',
    AboutHotSlideContent: 'Über HANDS on TECHNOLOGY',
    TeamNumbersSlideContent: 'Teams in Zahlen',
    QrPlanSlideContent: 'Online-Zeitplan',
    QrWifiSlideContent: 'WLAN und Online-Zeitplan',
    SurveyTeamsSlideContent: 'Wie war’s für euch?',
    SurveyCoachesSlideContent: 'Wie war’s mit eurem Team?',
    PublicPlanUpcomingSlideContent: 'Jetzt und gleich',
    PublicPlanNextEventSlideContent: 'Als Nächstes',
    RobotGameSlideContent: 'Robot-Game-Ergebnisse',
    FutureGameSlideContent: 'Spiel-Ergebnisse',
    TeamsTableSlideContent: 'Unsere Teams',
    TeamsMapSlideContent: 'Unsere Teams',
    PhotosSlideContent: 'Eindrücke vom Tag',
    PartnersSlideContent: 'Vielen Dank an unsere Partner',
};

/** Not a free design and not a website that covers everything. */
export function hasFrame(type: string): boolean {
    return type in DEFAULT_HEADINGS;
}

/** Free slides have a heading only if one is entered. */
export function hasHeading(type: string): boolean {
    return hasFrame(type) || type === 'FabricSlideContent';
}

/** The logos of the event can be in the footer, unless they are what the slide shows. */
export function canShowEventLogos(type: string): boolean {
    return !['UrlSlideContent', 'PartnersSlideContent'].includes(type);
}

/** The logo of the season can be at the top, unless the slide shows it in large. */
export function canShowSeasonLogo(type: string): boolean {
    return !['UrlSlideContent', 'SeasonSlideContent'].includes(type);
}

export function defaultHeading(type: string, content?: object | null): string {
    const season = type === 'SeasonSlideContent' && content && 'season' in content ? content.season : '';
    return season ? `Die Saison ${season}` : DEFAULT_HEADINGS[type] ?? '';
}

export function readFrameSettings(data: any, type: string): FrameSettings & {background?: object} {
    const settings = {
        heading: String(data.heading ?? '').trim(),
        showSeasonLogo: flag(data.showSeasonLogo, hasFrame(type)),
        showEventLogos: flag(data.showEventLogos, hasFrame(type)),
    };
    return hasFrame(type) && data.heading === undefined ? {...settings, ...headingFromElements(data.background)} : settings;
}

function flag(value: unknown, fallback: boolean): boolean {
    return value === undefined ? fallback : value === true || value === 1 || value === '1';
}

/** Older slides have their heading as a text box at the top. The texts FLOW put there become the default heading. */
function headingFromElements(background: unknown): {heading: string, background: object} {
    const elements = slideElements(background);
    const title = elements.objects.find((o) =>
        o.type === 'Textbox' && o.top >= 0 && o.top < 60 && o.fontSize >= 24 && o.width >= 300);
    if (!title) {
        return {heading: '', background: elements};
    }
    const text = String(title.text ?? '').replace(/\s+/g, ' ').trim();
    return {
        heading: ['Aktuell läuft', 'Als nächstes'].includes(text) ? '' : text,
        background: {...elements, objects: elements.objects.filter((o) => o !== title)},
    };
}

/** Slides that belong to one program show its logo. Displays have no login, so the catalog is not there to ask. */
const PROGRAM_LOGO_STEMS: Record<string, string> = {
    RobotGameSlideContent: 'fll_challenge',
    FutureGameSlideContent: 'fll_future8',
    SurveyTeamsSlideContent: 'fll_future8',
    SurveyCoachesSlideContent: 'fll_future8',
};

export function programLogoStem(type: string): string | null {
    return PROGRAM_LOGO_STEMS[type] ?? null;
}
