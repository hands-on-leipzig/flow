<script setup lang="ts">
import {computed, inject, nextTick, onUnmounted, ref, watch} from "vue";
import {slidesPaused, useHeldByEnter} from "../slidePause";
import {slideSecondsKey} from "../slideSeconds";
import {emptyMapText, isPlace, regions, splitFar, type Place, type TeamPlaces} from "./teamPlaces";
import {atEdge, inPicture} from "./mapEdge";
import {spreadOut} from "./spreadOut";
import MissingTeams from "./MissingTeams.vue";
import TeamsMap, {type MapView} from "./TeamsMap.vue";
import TeamsMapLabels from "./TeamsMapLabels.vue";
import VenuePin from "./VenuePin.vue";

/** First the whole map with the number of teams, then one region after the other with the names. */
const props = defineProps<{places: TeamPlaces, active: boolean}>();
const emit = defineEmits<{ (e: 'next'): void }>();

const STOP_SECONDS = 6;

const split = computed(() => splitFar(props.places.towns.filter(isPlace), props.places.venue));
const areas = computed<Place[][]>(() => [...regions(split.value.near), ...split.value.far.map((place) => [place])]);
/** The overview comes first, unless one region is already everything. */
const stops = computed<(Place[] | null)[]>(() => areas.value.length > 1 ? [null, ...areas.value] : areas.value);

const index = ref(0);
watch(stops, ({length}) => { if (index.value >= length) index.value = 0; });
const area = computed(() => stops.value[index.value] ?? null);
const venue = computed(() => props.places.venue);
const focus = computed(() => area.value
    ? area.value.map(({point}) => point)
    : [...split.value.near.map(({point}) => point), ...venue.value ? [venue.value] : []]);

const slideSeconds = inject(slideSecondsKey, ref(15));
const heldByKey = useHeldByEnter(() => props.active);
const running = computed(() => props.active && !heldByKey.value && !slidesPaused.value);
const seconds = computed(() => Math.max(STOP_SECONDS, slideSeconds.value / Math.max(1, stops.value.length)));

let timer: ReturnType<typeof setTimeout> | undefined;

function run() {
  clearTimeout(timer);
  if (!running.value) return;
  timer = setTimeout(async () => {
    if (index.value + 1 < stops.value.length) {
      index.value++;
      run();
      return;
    }
    emit('next');
    // Still shown if it is the only slide.
    await nextTick();
    if (props.active) {
      index.value = 0;
      run();
    }
  }, seconds.value * 1000);
}

watch(() => props.active, (active) => { if (active) index.value = 0; });
watch([running, seconds], run, {immediate: true});
onUnmounted(() => clearTimeout(timer));

function handleArrow(direction: 'left' | 'right'): boolean {
  const target = index.value + (direction === 'right' ? 1 : -1);
  if (target < 0 || target >= stops.value.length) return false;
  index.value = target;
  run();
  return true;
}

defineExpose({handleArrow});

/** The number of teams of every town, next to each other and not on the venue. */
function counts(view: MapView) {
  const diameter = view.height * 0.063;
  const {inside, outside} = inPicture(split.value.far, view, diameter);
  const all = [
    ...[...split.value.near, ...inside].map((place) => ({place, at: view.project(place.point)})),
    ...atEdge(outside, view, venue.value, diameter * 0.6),
  ];
  const pin = venue.value && view.project(venue.value);
  const spots = spreadOut(all.map(({at}) => at), pin ? [{x: pin.x, y: pin.y - diameter * 0.6}] : [], diameter, view);
  return all.map(({place}, position) => ({place, at: spots[position]}));
}

/** The venue, if it is in the picture. */
function venueIn({width, height, project}: MapView) {
  if (!venue.value) return null;
  const {x, y} = project(venue.value);
  return x > width * 0.03 && x < width * 0.97 && y > height * 0.08 && y < height * 0.98 ? venue.value : null;
}
</script>

<template>
  <div class="teams-tour">
    <TeamsMap :focus="focus" class="teams-tour__map">
      <template #empty>{{ emptyMapText(places) }}</template>
      <template #default="view">
        <TeamsMapLabels v-if="area" :key="index" v-bind="view" :places="area" :far="[]" :venue="venueIn(view)" show-town/>
        <template v-else>
          <VenuePin v-if="venue" :at="view.project(venue)"/>
          <span v-for="{place, at} in counts(view)" :key="place.name" class="teams-tour__count"
                :style="{ left: `${at.x}px`, top: `${at.y}px` }">{{ place.teams.length }}</span>
        </template>
        <div v-if="stops.length > 1" class="teams-tour__stops" aria-hidden="true">
          <span v-for="(_, stop) in stops" :key="stop" :class="{ 'is-current': stop === index }"></span>
        </div>
      </template>
    </TeamsMap>
    <MissingTeams :places="places"/>
  </div>
</template>

<style scoped>
.teams-tour {
  display: flex;
  flex-direction: column;
  height: 100%;
}

.teams-tour__map {
  flex: 1;
}

.teams-tour__count {
  position: absolute;
  display: flex;
  box-sizing: border-box;
  align-items: center;
  justify-content: center;
  width: 4.4cqh;
  height: 4.4cqh;
  border: 0.4cqh solid #fff;
  border-radius: 50%;
  background: #f78b1f;
  box-shadow: 0 1px 4px rgba(15, 23, 42, 0.5);
  color: #0f172a;
  font-size: 2.4cqh;
  font-weight: 700;
  line-height: 1;
  transform: translate(-50%, -50%);
}

.teams-tour__stops {
  position: absolute;
  bottom: 0;
  left: 0;
  display: flex;
  gap: 0.8cqh;
  padding: 0.8cqh 1.2cqh;
  border-top-right-radius: 1cqh;
  background: rgba(255, 255, 255, 0.85);
}

.teams-tour__stops span {
  width: 1.2cqh;
  height: 1.2cqh;
  border-radius: 50%;
  background: #94a3b8;
}

.teams-tour__stops .is-current {
  background: #f78b1f;
}
</style>
