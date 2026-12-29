import type {ScoresResponse} from "@/services/useScores";

export type ResultCell = {
    text: string,
    /** The value that decides about the place. */
    best?: boolean,
};

export type ResultRow = { id: number, rank: number, name: string, cells: ResultCell[] };

/** One table of a result slide. Long tables are spread over several pages. */
export type ResultTableData = {
    /** Second line of the heading, only for tables that need one. */
    title?: string,
    columns: string[],
    rows: ResultRow[],
    onOnePage?: boolean,
};

export type FutureGameResponse = {
    rounds?: { round: number, label: string, visible: boolean }[],
    teams?: { id: number, name: string, points: (number | null)[], average: number, rank: number }[],
};

const NOT_RELEASED = '';
const NO_SCORE = '–';

/** Preliminary rounds with a column each, and the quarter final once it is released. */
export function robotGameTables(scores: ScoresResponse | null): ResultTableData[] {
    const released = scores?.released ?? [];
    const tables: ResultTableData[] = [];
    const preliminary = ['vr1', 'vr2', 'vr3'].map((round) => released.includes(round));
    if (preliminary.includes(true) && scores?.rounds?.VR) {
        tables.push({
            columns: preliminary.map((_, index) => `Runde ${index + 1}`),
            rows: rowsByBestScore(scores.rounds.VR, preliminary),
        });
    }
    if (released.includes('vf') && scores?.rounds?.VF) {
        tables.push({
            title: 'Viertelfinale',
            columns: ['Punkte'],
            rows: rowsByBestScore(scores.rounds.VF, [true]),
            onOnePage: true,
        });
    }
    return tables;
}

/** The best score decides. The other scores only order teams that share a place. */
function rowsByBestScore(teams: Record<string, { name: string, scores: { points: number | string }[] }>, released: boolean[]): ResultRow[] {
    const rows = Object.entries(teams).map(([id, team]) => {
        const points = released.map((isReleased, index) =>
            isReleased && team.scores[index] ? Number(team.scores[index].points) : null);
        const sorted = points.filter((value) => value !== null).sort((a, b) => b - a);
        return {id: Number(id), name: team.name, points, sorted};
    });
    rows.sort((a, b) => {
        for (let i = 0; i < released.length; i++) {
            const difference = (b.sorted[i] ?? -1) - (a.sorted[i] ?? -1);
            if (difference) return difference;
        }
        return a.name.localeCompare(b.name, 'de');
    });
    return rows.map((row) => ({
        id: row.id,
        name: row.name,
        rank: rows.findIndex((other) => other.sorted[0] === row.sorted[0]) + 1,
        cells: row.points.map((value, index) => ({
            text: value === null ? (released[index] ? NO_SCORE : NOT_RELEASED) : String(value),
            best: value !== null && value > 0 && value === row.sorted[0],
        })),
    }));
}

/** A column for every planned round but the last, and the average, which decides. */
export function futureGameTables(game: FutureGameResponse | null): ResultTableData[] {
    const rounds = game?.rounds ?? [];
    if (!game?.teams?.length || !rounds.some((round) => round.visible)) {
        return [];
    }
    return [{
        columns: [...rounds.map((round) => round.label), 'Ø'],
        rows: game.teams.map((team) => ({
            id: team.id,
            name: team.name,
            rank: team.rank,
            cells: [
                ...rounds.map((round, index) => ({
                    text: round.visible ? String(team.points[index] ?? NO_SCORE) : NOT_RELEASED,
                })),
                {text: team.average.toLocaleString('de-DE', {minimumFractionDigits: 1, maximumFractionDigits: 1}), best: team.average > 0},
            ],
        })),
    }];
}

const EXAMPLE_TEAMS = ['Bricktastics', 'Glühwürmchen', 'Robo Rangers', 'Die Tüftler'];

/** Shown in thumbnails as long as there are no results. */
export const ROBOT_GAME_EXAMPLE: ScoresResponse = {
    released: ['vr1', 'vr2'],
    rounds: {
        VR: Object.fromEntries(EXAMPLE_TEAMS.map((name, index) =>
            [index + 1, {name, scores: [{points: 285 - index * 20}, {points: 310 - index * 35}]}])),
    },
};

export const FUTURE_GAME_EXAMPLE: FutureGameResponse = {
    rounds: [1, 2, 3].map((round) => ({round, label: `Runde ${round}`, visible: round < 3})),
    teams: EXAMPLE_TEAMS.map((name, index) => ({
        id: index + 1, name, points: [140 - index * 15, 165 - index * 15, null], average: 152.5 - index * 15, rank: index + 1,
    })),
};
