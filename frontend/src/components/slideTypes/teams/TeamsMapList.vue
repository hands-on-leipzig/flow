<script setup lang="ts">
import {computed, nextTick, ref} from "vue";
import {slidesPaused, useHeldByEnter} from "../slidePause";
import {useScrollThenHold} from "../useScrollThenHold";
import {atEdge, inPicture} from "./mapEdge";
import {spreadOut} from "./spreadOut";
import {emptyMapText, isPlace, splitFar, type TeamPlaces} from "./teamPlaces";
import TeamsMap, {type MapView} from "./TeamsMap.vue";
import VenuePin from "./VenuePin.vue";

/** Numbers on the map, and next to it all teams by town. */
const props = defineProps<{places: TeamPlaces, active: boolean}>();
const emit = defineEmits<{ (e: 'next'): void }>();

const split = computed(() => splitFar(props.places.towns.filter(isPlace), props.places.venue));
const focus = computed(() => [...split.value.near.map(({point}) => point), ...props.places.venue ? [props.places.venue] : []]);

const known = computed(() => props.places.towns.filter((town) => town.point || town.searching));
const numbers = computed(() => new Map(known.value.map((town, index) => [town.name, index + 1])));
const unknown = computed(() => props.places.towns.filter((town) => !town.point && !town.searching));

/** In shares of the height of the map, so that the numbers are as large as the letters of the list. */
const MARKER = 0.058;

function markers(view: MapView) {
  const diameter = view.height * MARKER;
  const {inside, outside} = inPicture(split.value.far, view, diameter);
  const near = [...split.value.near, ...inside].map((place) => ({name: place.name, town: view.project(place.point), angle: null as number | null}));
  const far = atEdge(outside, view, props.places.venue, diameter)
      .map(({place, at, angle}) => ({name: place.name, town: at, angle}));
  const all = [...near, ...far];
  const venue = props.places.venue ? view.project(props.places.venue) : null;
  const fixed = venue ? [{x: venue.x, y: venue.y - diameter * 0.6}] : [];
  const spots = spreadOut(all.map(({town}) => town), fixed, diameter * 1.1, view);
  return {venue, towns: all.map((marker, index) => ({...marker, at: spots[index]}))};
}

const wrapper = ref<HTMLElement | null>(null);
const list = ref<HTMLElement | null>(null);
const heldByKey = useHeldByEnter(() => props.active);

// Letter sizes in shares of the height: the largest and the smallest that is still easy to read on a projector.
const LARGEST = 1 / 24;
const SMALLEST = 1 / 36;

/** Takes one or two columns, whichever allows larger letters, and returns how far the list has to scroll. */
function fit() {
  const element = wrapper.value;
  if (!element?.clientHeight || !list.value) return {scrolls: [], emPx: 16};
  const full = element.clientHeight * LARGEST;
  const least = element.clientHeight * SMALLEST;
  const overflow = (columns: number, size: number) => {
    element.dataset.columns = String(columns);
    element.style.setProperty('--list-font-size', `${size}px`);
    return Math.max(0, list.value!.offsetHeight - list.value!.parentElement!.clientHeight);
  };
  for (let size = full; size >= least; size -= full * 0.03) {
    for (const columns of [1, 2]) {
      if (overflow(columns, size) <= 1) return {scrolls: [], emPx: size};
    }
  }
  const size = (full + least) / 2;
  return {scrolls: [{element: list.value, px: overflow(2, size)}], emPx: size};
}

const {start} = useScrollThenHold({
  wrapper,
  fit,
  active: () => props.active,
  paused: () => heldByKey.value || slidesPaused.value,
  // Found towns do not change the height, unknown ones do.
  shape: () => JSON.stringify([known.value, unknown.value].map((towns) => towns.map(({name, teams}) => [name, teams])).concat([props.places.homeless as any])),
  onDone: async () => {
    emit('next');
    // Still shown if it is the only slide.
    await nextTick();
    if (props.active) start();
  },
});
</script>

<template>
  <div ref="wrapper" class="teams-list">
    <TeamsMap :focus="focus">
      <template #empty>{{ emptyMapText(places) }}</template>
      <template #default="view">
        <template v-for="{venue, towns} in [markers(view)]" :key="0">
          <svg class="teams-list__lines" :viewBox="`0 0 ${view.width} ${view.height}`">
            <template v-for="{name, town, at, angle} in towns" :key="name">
              <g v-if="angle === null">
                <line :x1="town.x" :y1="town.y" :x2="at.x" :y2="at.y"/>
                <circle :cx="town.x" :cy="town.y" :r="view.height * 0.008"/>
              </g>
            </template>
          </svg>
          <VenuePin v-if="venue" :at="venue"/>
          <span v-for="{name, at, angle} in towns" :key="name" class="teams-list__marker"
                :style="{ left: `${at.x}px`, top: `${at.y}px` }">
            {{ numbers.get(name) }}
            <i v-if="angle !== null" class="bi bi-caret-right-fill teams-list__arrow" :style="{ '--angle': `${angle}deg` }" aria-hidden="true"></i>
          </span>
        </template>
      </template>
    </TeamsMap>

    <div class="teams-list__card">
      <div class="teams-list__viewport">
        <div ref="list" class="teams-list__towns">
          <section v-for="town in known" :key="town.name" class="teams-list__town">
            <span class="teams-list__number">{{ numbers.get(town.name) }}</span>
            <h3>{{ town.name }}</h3>
            <p v-for="(team, index) in town.teams" :key="index"><img :src="team.logo" :alt="team.logoAlt"/>{{ team.name }}</p>
          </section>
          <section v-if="unknown.length || places.homeless.length" class="teams-list__town">
            <h3>Nicht auf der Karte</h3>
            <template v-for="town in unknown" :key="town.name">
              <p v-for="(team, index) in town.teams" :key="index">
                <img :src="team.logo" :alt="team.logoAlt"/><span>{{ team.name }} <small>{{ town.name }}</small></span>
              </p>
            </template>
            <p v-for="(team, index) in places.homeless" :key="index"><img :src="team.logo" :alt="team.logoAlt"/>{{ team.name }}</p>
          </section>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.teams-list {
  display: grid;
  grid-template-columns: minmax(0, 1.9fr) minmax(0, 1fr);
  grid-template-rows: minmax(0, 1fr);
  gap: 1.5cqw;
  height: 100%;
  color: #0f172a;
  font-size: var(--list-font-size, 16px);
}

.teams-list[data-columns="2"] {
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
}

.teams-list__lines {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  fill: #f78b1f;
  stroke: #0f172a;
  stroke-width: 0.25cqh;
}

.teams-list__marker {
  position: absolute;
  display: flex;
  box-sizing: border-box;
  align-items: center;
  justify-content: center;
  width: 4cqh;
  height: 4cqh;
  border: 0.3cqh solid #fff;
  border-radius: 50%;
  background: #f78b1f;
  box-shadow: 0 1px 4px rgba(15, 23, 42, 0.5);
  color: #0f172a;
  font-size: 2.2cqh;
  font-weight: 700;
  line-height: 1;
  transform: translate(-50%, -50%);
}

/* Goes around the number, on the side of the far town. */
.teams-list__arrow {
  position: absolute;
  color: #f78b1f;
  font-size: 2.4cqh;
  transform: rotate(var(--angle)) translateX(2.5cqh);
}

.teams-list__card {
  display: flex;
  box-sizing: border-box;
  align-self: start;
  max-height: 100%;
  min-height: 0;
  padding: 1.4cqh 1.6cqh;
  border-radius: 1.6cqh;
  background: rgba(255, 255, 255, 0.95);
  box-shadow: 0 2px 12px rgba(15, 23, 42, 0.12);
}

.teams-list__viewport {
  flex: 1;
  min-width: 0;
  min-height: 0;
  overflow: hidden;
}

.teams-list[data-columns="2"] .teams-list__towns {
  columns: 2;
  column-gap: 1em;
}

.teams-list__town {
  position: relative;
  min-height: 1.9em;
  padding: 0 0 0.45em 2.1em;
  break-inside: avoid;
}

.teams-list__number {
  position: absolute;
  top: 0;
  left: 0;
  width: 1.6em;
  height: 1.6em;
  border-radius: 50%;
  background: #f78b1f;
  color: #0f172a;
  font-size: 0.9em;
  font-weight: 700;
  line-height: 1.6em;
  text-align: center;
}

.teams-list__town h3 {
  margin: 0;
  color: #475569;
  font-size: 0.85em;
  font-weight: 400;
  line-height: 1.35;
  overflow-wrap: anywhere;
}

.teams-list__town p {
  display: flex;
  gap: 0.35em;
  margin: 0;
  font-weight: 700;
  line-height: 1.3;
  overflow-wrap: anywhere;
}

.teams-list__town img {
  flex-shrink: 0;
  width: 1.2em;
  height: 1.2em;
  object-fit: contain;
}

.teams-list__town small {
  color: #475569;
  font-size: 0.8em;
  font-weight: 400;
}
</style>
