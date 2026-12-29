import {computed, onScopeDispose, ref, shallowRef, watch, type ComputedRef, type Ref} from "vue";
import type {FutureGameResponse} from "@/models/resultTable";
import type {ScoresResponse} from "@/services/useScores";
import {loadTeamLanes, type TeamLaneTeam} from "../teams/teamLanes";

const CHALLENGE = 3;
const FUTURE_8 = 8;

const QUARTER_FINAL = 4;
const QUARTER_FINAL_TEAMS = 8;

const DEFAULT_ROUNDS = [1, 2, 3].map((round) => ({round, label: `Runde ${round}`, visible: false}));
/** The rounds of the plan, or three as long as there is no plan. */
const futureRounds = shallowRef<NonNullable<FutureGameResponse['rounds']>>(DEFAULT_ROUNDS);

/** How far the game is. Every state includes the ones before. */
type TestState = { value: number, label: string };

export type ResultTest = {
    label: string,
    /** Null shows the real results. Only the preview window sets it. */
    state: Ref<number | null>,
    states: ComputedRef<TestState[]>,
};

const afterRounds = (count: number): TestState[] => [
    {value: 0, label: 'Noch keine'},
    ...Array.from({length: count}, (_, index) => ({value: index + 1, label: `Nach Runde ${index + 1}`})),
];

/** What the preview window can set, by the type of the slide. */
export const RESULT_TESTS: Record<string, ResultTest> = {
    RobotGameSlideContent: {
        label: 'Robot-Game-Ergebnisse zum Testen',
        state: ref(null),
        states: computed(() => [...afterRounds(3), {value: QUARTER_FINAL, label: 'Mit Viertelfinale'}]),
    },
    FutureGameSlideContent: {
        label: 'Spiel-Ergebnisse zum Testen',
        state: ref(null),
        // The points of the last round are never shown.
        states: computed(() => afterRounds(futureRounds.value.length - 1)),
    },
};

export function resetResultTests() {
    Object.values(RESULT_TESTS).forEach((test) => { test.state.value = null; });
}

/** Results for the chosen state with the teams of the event and invented points. Nothing is stored. */
function useTestResults<T>(eventId: number, program: number, testState: Ref<number | null>, build: (teams: TeamLaneTeam[], state: number) => T) {
    const results = shallowRef<T | null>(null);
    let teams: TeamLaneTeam[] | null = null;

    async function update(state: number | null) {
        if (state === null) {
            results.value = null;
            return;
        }
        if (!teams) {
            try {
                teams = (await loadTeamLanes(eventId)).find((lane) => Number(lane.program_id) === program)?.teams ?? [];
            } catch (error) {
                console.error('Teams could not be loaded:', error);
            }
        }
        if (testState.value === state) {
            results.value = build(teams ?? [], state);
        }
    }

    onScopeDispose(watch(testState, update, {immediate: true}));
    return results;
}

/** The same points every time, so that a round keeps its points when the next one is added. */
function points(team: number, round: number, min: number, max: number): number {
    const wave = Math.sin((team + 1) * 12.9898 + round * 78.233) * 43758.5453;
    return min + Math.round((wave - Math.floor(wave)) * (max - min) / 5) * 5;
}

export function useRobotGameTestResults(eventId: number) {
    return useTestResults<ScoresResponse>(eventId, CHALLENGE, RESULT_TESTS.RobotGameSlideContent.state, (teams, state) => {
        const rounds = [1, 2, 3].filter((round) => round <= state);
        const preliminary = teams.map((team, index) => ({
            name: team.name ?? '',
            scores: rounds.map((round) => ({points: points(index, round, 60, 450)})),
        }));
        const best = (index: number) => Math.max(...preliminary[index].scores.map((score) => score.points));
        const finalists = teams.map((_, index) => index).sort((a, b) => best(b) - best(a)).slice(0, QUARTER_FINAL_TEAMS);
        const quarterFinal = state >= QUARTER_FINAL;
        return {
            released: [...rounds.map((round) => `vr${round}`), ...(quarterFinal ? ['vf'] : [])],
            rounds: {
                VR: Object.fromEntries(preliminary.map((team, index) => [index + 1, team])),
                ...(quarterFinal && {
                    VF: Object.fromEntries(finalists.map((index) => [index + 1, {
                        name: preliminary[index].name,
                        scores: [{points: points(index, QUARTER_FINAL, 200, 500)}],
                    }])),
                }),
            },
        };
    });
}

export function useFutureGameTestResults(eventId: number, plannedRounds: () => FutureGameResponse['rounds']) {
    onScopeDispose(watch(plannedRounds, (rounds) => {
        futureRounds.value = rounds?.length ? rounds : DEFAULT_ROUNDS;
    }, {immediate: true}));

    return useTestResults<FutureGameResponse>(eventId, FUTURE_8, RESULT_TESTS.FutureGameSlideContent.state, (teams, state) => {
        const rounds = futureRounds.value.map((round, index) => ({...round, visible: index < state}));
        const rows = teams.map((team, index) => {
            const values = rounds.map((round) => round.visible ? points(index, round.round, 20, 200) : null);
            const average = state ? values.reduce((sum, value) => sum + (value ?? 0), 0) / state : 0;
            return {id: index + 1, name: team.name ?? '', points: values, average, rank: 0};
        }).sort((a, b) => b.average - a.average);
        return {
            rounds,
            teams: rows.map((row) => ({...row, rank: rows.findIndex((other) => other.average === row.average) + 1})),
        };
    });
}
