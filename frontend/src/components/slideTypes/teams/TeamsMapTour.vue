<script setup lang="ts">
import {computed, inject, nextTick, onUnmounted, ref, watch} from "vue";
import {slidesPaused, useHeldByEnter} from "../slidePause";
import {slideSecondsKey} from "../slideSeconds";
import {emptyMapText, isPlace, regions, splitFar, type Place, type TeamPlaces} from "./teamPlaces";
import {atEdge, inPicture} from "./mapEdge";
import {circleAround} from "./areaCircles";
import {spreadOut} from "./spreadOut";
import MissingTeams from "./MissingTeams.vue";
import TeamsMap, {type MapView} from "./TeamsMap.vue";
import TeamsMapLabels from "./TeamsMapLabels.vue";
import VenuePin from "./VenuePin.vue";

/** First the whole map with a circle for every region, then one region after the other with the names. */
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

/** One circle for every region that follows, with its number of teams. */
function circles(view: MapView) {
  const text = view.height * 0.08;
  const {outside} = inPicture(split.value.far, view, text);
  const edge = new Map(atEdge(outside, view, venue.value, text * 1.5).map((far) => [far.place, far]));
  const inside = (at: number, radius: number, size: number) => Math.min(Math.max(at, Math.min(radius, size / 2)), Math.max(size - radius, size / 2));
  const all = areas.value.map((places) => {
    const far = edge.get(places[0]);
    const circle = circleAround(far ? [far.at] : places.map(({point}) => view.project(point)));
    const radius = Math.max(circle.radius + text * 0.5, text);
    return {
      x: inside(circle.x, radius + text * 0.1, view.width),
      y: inside(circle.y, radius + text * 0.1, view.height),
      radius,
      angle: far?.angle ?? null,
      teams: places.reduce((sum, place) => sum + place.teams.length, 0),
    };
  });
  const pin = venue.value && view.project(venue.value);
  const spots = spreadOut(all, pin ? [{x: pin.x, y: pin.y - text * 0.4}] : [], text * 2, view);
  return all.map((circle, position) => {
    const at = spots[position];
    // Large circles stay where the teams are and only the text moves, small ones move with their text.
    const apart = Math.hypot(at.x - circle.x, at.y - circle.y);
    const pull = Math.max(0, apart - (circle.radius - text)) / (apart || 1);
    return {...circle, x: circle.x + (at.x - circle.x) * pull, y: circle.y + (at.y - circle.y) * pull, at};
  }).sort((a, b) => b.radius - a.radius);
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
          <template v-for="list in [circles(view)]" :key="0">
            <span v-for="({x, y, radius, angle}, position) in list" :key="`circle-${position}`" class="teams-tour__circle"
                  :style="{ left: `${x}px`, top: `${y}px`, width: `${radius * 2}px`, height: `${radius * 2}px` }">
              <span v-if="angle !== null" class="teams-tour__arrow" :style="{ transform: `rotate(${angle}deg)` }"></span>
            </span>
            <VenuePin v-if="venue" :at="view.project(venue)"/>
            <span v-for="({at, teams}, position) in list" :key="`text-${position}`" class="teams-tour__count"
                  :style="{ left: `${at.x}px`, top: `${at.y}px` }">
              <b>{{ teams }}</b>{{ teams === 1 ? 'Team' : 'Teams' }}
            </span>
          </template>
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

.teams-tour__circle {
  position: absolute;
  box-sizing: border-box;
  border: 0.5cqh solid #f78b1f;
  border-radius: 50%;
  background: rgba(255, 237, 213, 0.6);
  box-shadow: 0 1px 6px rgba(15, 23, 42, 0.3);
  transform: translate(-50%, -50%);
}

/* Points from the edge of the map to a region outside. */
.teams-tour__arrow {
  position: absolute;
  inset: -0.5cqh;
}

.teams-tour__arrow::after {
  content: '';
  position: absolute;
  top: 50%;
  left: 100%;
  border: 1.2cqh solid transparent;
  border-right-width: 0;
  border-left: 1.6cqh solid #f78b1f;
  transform: translateY(-50%);
}

.teams-tour__count {
  position: absolute;
  display: flex;
  flex-direction: column;
  align-items: center;
  color: #0f172a;
  font-size: 2.5cqh;
  font-weight: 700;
  line-height: 1.1;
  transform: translate(-50%, -50%);
}

.teams-tour__count b {
  font-size: 4.6cqh;
  font-weight: 700;
  line-height: 1;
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
