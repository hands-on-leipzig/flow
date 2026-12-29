const SEASON_LOGO_DEFAULT: Record<string, boolean> = {
    RobotGameSlideContent: true,
    FutureGameSlideContent: true,
    PublicPlanSlideContent: true,
    PublicPlanNextSlideContent: true,
    PublicPlanUpcomingSlideContent: true,
    PublicPlanNextEventSlideContent: true,
    TeamsMapSlideContent: true,
    UrlSlideContent: false,
    FabricSlideContent: false,
    TeamsTableSlideContent: false,
    ImageSlideContent: false,
};

export function readShowSeasonLogo(data: object, type: string): boolean {
    if (Object.prototype.hasOwnProperty.call(data, 'showSeasonLogo')) {
        const value = (data as {showSeasonLogo?: unknown}).showSeasonLogo;
        return value === true || value === 1 || value === '1';
    }
    return SEASON_LOGO_DEFAULT[type] === true;
}
