<script setup lang="ts">
import {computed, nextTick, onMounted, onUnmounted, ref} from "vue";
import {TeamsTableSlideContent} from "../../../models/teamsTableSlideContent";
import ProgramOfficialName from "@/components/atoms/ProgramOfficialName.vue";
import {programLogoAlt, programLogoSrc} from "../../../utils/images";
import {programId, programOfficialHtml, type EventProgramRef} from "@/utils/eventPrograms";
import {EXPLORE_GROUP_COLOR} from "@/utils/exploreGroups";
import {loadEventPrograms, loadTeamLanes, programForLane, selectedLanes, type TeamLaneTeam} from "./teamLanes";
import {slidesPaused, useHeldByEnter} from "../slidePause";
import {useScrollThenHold} from "../useScrollThenHold";

const props = withDefaults(defineProps<{
  content: TeamsTableSlideContent,
  preview: boolean,
  eventId: number,
  visible?: boolean
}>(), {
  preview: false,
  visible: false
});

const emit = defineEmits<{ (e: 'next'): void }>();

type TeamRow = {
  name: string,
  meta: string,
}

type LaneCard = {
  key: string,
  program: EventProgramRef,
  /** Vormittag or Nachmittag, with two Explore groups on one day. */
  halfDay: string,
  color: string,
  teams: TeamRow[],
}

const lanes = ref<LaneCard[]>([]);
const loaded = ref(false);
const wrapperRef = ref<HTMLElement | null>(null);

const active = computed(() => props.visible && !props.preview);
const heldByKey = useHeldByEnter(() => active.value);

// The least width of a program and the height, in letters: about seven teams with two lines each.
const LANE_EM = 15;
const HEIGHT_EM = 24;
/** Lists that are only a little too long get smaller letters instead of scrolling. */
const LEAST_SHRINK = 0.8;

/** Sets the letter size and returns how far each program has to scroll. */
function fit() {
  const wrapper = wrapperRef.value;
  if (!wrapper?.clientHeight) return {scrolls: [], emPx: 16};

  const full = Math.min(wrapper.clientHeight / HEIGHT_EM, wrapper.clientWidth / (LANE_EM * Math.max(1, lanes.value.length)));
  const measure = (emPx: number) => {
    wrapper.style.setProperty('--table-font-size', `${emPx}px`);
    const scrolls = [...wrapper.querySelectorAll<HTMLElement>('.teams-lane__list')].map((element) => ({
      element,
      px: Math.max(0, element.offsetHeight - element.parentElement!.clientHeight),
    }));
    return {scrolls, emPx};
  };

  for (let size = full; size >= full * LEAST_SHRINK; size -= full * 0.02) {
    const fitted = measure(size);
    if (fitted.scrolls.every(({px}) => px <= 1)) return {scrolls: [], emPx: size};
  }
  return measure(full);
}

const {start} = useScrollThenHold({
  wrapper: wrapperRef,
  fit,
  active: () => active.value,
  paused: () => heldByKey.value || slidesPaused.value,
  shape: () => JSON.stringify(lanes.value),
  onDone: async () => {
    emit('next');
    // Still shown if it is the only slide.
    await nextTick();
    if (active.value) start();
  },
});

function laneColor(program: EventProgramRef): string {
  return program.color_hex ? `#${String(program.color_hex).replace(/^#/, '')}` : '#334155';
}

const HALF_DAY = {1: 'Vormittag', 2: 'Nachmittag'} as const;

/** One card per Explore group. Teams without a place in the plan yet get their own, after these. */
function splitByHalfDay(teams: TeamLaneTeam[]) {
  return ([1, 2, null] as const).map((group) => ({
    group,
    teams: teams.filter((team) => (team?.explore_group ?? null) === group),
  }));
}

async function fetchTeams() {
  try {
    const [laneRows, eventProgramRows] = await Promise.all([
      loadTeamLanes(props.eventId),
      loadEventPrograms(props.eventId),
    ]);
    const cards = selectedLanes(laneRows, props.content.programs).flatMap((lane) => {
      const program = programForLane(lane, eventProgramRows);
      return splitByHalfDay(Array.isArray(lane.teams) ? lane.teams : []).map(({group, teams}) => ({
        key: `${programId(program)}-${group ?? 0}`,
        program,
        halfDay: group ? HALF_DAY[group] : '',
        color: group ? EXPLORE_GROUP_COLOR[group] : laneColor(program),
        teams: teams.map((team) => ({
          name: team?.name || '–',
          meta: [team?.ref, team?.organization, team?.location].filter(Boolean).join(' · '),
        })),
      }));
    });
    lanes.value = cards.filter((lane) => lane.teams.length > 0);
    loaded.value = true;
  } catch (error) {
    console.error("Error fetching teams:", error);
  }
}

const REFRESH_MS = 5 * 60 * 1000;
let refreshTimer: ReturnType<typeof setInterval> | undefined;

onMounted(() => {
  fetchTeams();
  if (!props.preview) refreshTimer = setInterval(fetchTeams, REFRESH_MS);
});
onUnmounted(() => clearInterval(refreshTimer));
</script>

<template>
  <div class="relative w-full h-full overflow-hidden">
    <div class="relative w-full h-full">
      <div ref="wrapperRef" class="teams-shell">
        <div
          class="teams-grid"
          :style="{ '--lane-count': Math.max(1, lanes.length) }"
        >
          <div v-if="loaded && !lanes.length" class="teams-empty">Keine Teams vorhanden</div>
          <article
            v-for="lane in lanes"
            :key="lane.key"
            class="teams-lane"
            :style="{ '--lane-color': lane.color }"
          >
            <header class="teams-lane__head">
              <img
                :src="programLogoSrc(lane.program)"
                :alt="programLogoAlt(lane.program)"
                class="teams-lane__logo"
              />
              <h3 class="teams-lane__title">
                <ProgramOfficialName :html="programOfficialHtml(lane.program)"/>
                <span v-if="lane.halfDay" class="teams-lane__half-day">{{ lane.halfDay }}</span>
              </h3>
            </header>
            <div class="teams-lane__viewport">
              <ol class="teams-lane__list">
                <li v-for="(team, index) in lane.teams" :key="`${index}-${team.name}`" class="teams-lane__item">
                  <span class="teams-lane__name">{{ team.name }}</span>
                  <span v-if="team.meta" class="teams-lane__meta">{{ team.meta }}</span>
                </li>
              </ol>
            </div>
          </article>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.teams-shell {
  width: 100%;
  height: 100%;
}

.teams-grid {
  display: grid;
  grid-template-columns: repeat(var(--lane-count, 1), minmax(0, 1fr));
  gap: 1.25em;
  grid-template-rows: minmax(0, 1fr);
  align-items: start;
  height: 100%;
  font-size: var(--table-font-size, 16px);
  color: #0f172a;
}

.teams-lane {
  display: flex;
  flex-direction: column;
  gap: 0.5em;
  max-height: 100%;
  padding: 0.7em 1em;
  border-radius: 0.45em;
  border: 1px solid #e2e8f0;
  border-left: 0.3em solid var(--lane-color);
  background: rgba(255, 255, 255, 0.95);
  box-shadow: 0 2px 12px rgba(15, 23, 42, 0.12);
  overflow: hidden;
}

.teams-lane__head {
  display: flex;
  align-items: center;
  gap: 0.55em;
  flex-shrink: 0;
  min-width: 0;
}

.teams-lane__viewport {
  min-height: 0;
  overflow: hidden;
}

.teams-lane__logo {
  width: 1.8em;
  height: 1.8em;
  flex-shrink: 0;
  object-fit: contain;
}

.teams-lane__title {
  margin: 0;
  flex: 1;
  min-width: 0;
  font-size: 1.05em;
  font-weight: 700;
  letter-spacing: -0.01em;
  line-height: 1.3;
}

.teams-lane__half-day {
  display: block;
  font-size: 0.9em;
  font-weight: 400;
  color: #475569;
}

.teams-lane__list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
}

.teams-lane__item {
  display: flex;
  flex-direction: column;
  gap: 0.12em;
  padding: 0.55em 0.15em;
  border-top: 1px solid rgba(148, 163, 184, 0.28);
  min-width: 0;
}

.teams-lane__item:first-child {
  border-top: none;
  padding-top: 0.15em;
}

.teams-lane__name {
  font-weight: 700;
  line-height: 1.3;
  overflow-wrap: anywhere;
}

.teams-lane__meta {
  font-size: 0.85em;
  line-height: 1.35;
  color: #64748b;
  overflow-wrap: anywhere;
}

.teams-empty {
  grid-column: 1 / -1;
  justify-self: center;
  padding: 0.6em 1.2em;
  border-radius: 0.5em;
  background: rgba(255, 255, 255, 0.85);
  font-weight: 600;
  color: #475569;
}
</style>
