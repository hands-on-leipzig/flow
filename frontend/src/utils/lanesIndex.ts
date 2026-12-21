// utils/lanesIndex.ts
export type LaneRow = {
    first_program: number; // 2 = Explore; Challenge and Future 8+ rows are ignored
    teams: number;
    lanes: number;
    tables?: number | null;
    note?: string | null;
    recommended?: boolean | null;
    suggested?: number | null;
};

export type LaneMeta = { note?: string; recommended?: boolean; suggested?: boolean }

/** Allowed Explore lanes per team count. Challenge and Future 8+ use useRobotGameConfig. */
export type LanesIndex = {
    explore: Record<string, number[]>;   // key: `${teams}`
    metaExplore: Record<string, Record<number, LaneMeta>>;
};

export function buildLanesIndex(rows: LaneRow[]): LanesIndex {
    const explore: Record<string, number[]> = {};
    const metaExplore: LanesIndex['metaExplore'] = {};

    for (const r of rows) {
        if (r.first_program !== 2) continue;
        const key = `${r.teams}`;
        (explore[key] ||= []).push(Number(r.lanes));
        (metaExplore[key] ||= {})[Number(r.lanes)] = {
            note: r.note ?? undefined,
            recommended: !!r.recommended,
            suggested: !!(r.suggested ?? 0),
        };
    }

    const dedupSort = (arr: number[]) => Array.from(new Set(arr)).sort((a, b) => a - b);
    for (const k in explore) explore[k] = dedupSort(explore[k]);

    return {explore, metaExplore};
}
