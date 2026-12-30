/** What a season is about, for the slide about it. Keys are the names in m_season; without a text the slide is skipped. */
const SEASON_TEXTS: Record<string, string[]> = {
    BIOGLOW: [
        'In dieser Saison dreht sich alles um die Ökosysteme unserer Welt.',
        'Die Teams entdecken, wie Natur und Technik zusammenspielen.',
        'Dafür erforschen sie ein eigenes Thema, bauen Modelle und Roboter aus LEGO, programmieren sie und stellen heute ihre Ergebnisse vor.',
    ],
};

export function seasonText(season: string): string[] {
    return SEASON_TEXTS[season.trim().toUpperCase()] ?? [];
}
