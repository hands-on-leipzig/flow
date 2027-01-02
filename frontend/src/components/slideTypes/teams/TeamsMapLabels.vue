<script setup lang="ts">
import {computed, onMounted, ref, watch} from "vue";
import {layoutLabels, LOGO, COLUMN_GAP, PADDING, ROW, type Box, type LabelItem} from "./labelLayout";
import {atEdge, inPicture} from "./mapEdge";
import type {Place} from "./teamPlaces";
import type {Point} from "./teamLanes";
import type {MapView} from "./TeamsMap.vue";
import VenuePin from "./VenuePin.vue";

/** The team names right on the map. */
const props = defineProps<MapView & {
  places: Place[],
  far: Place[],
  venue: Point | null,
  /** With the name of the town above the teams. */
  showTown?: boolean,
}>();

const emit = defineEmits<{ (e: 'complete', complete: boolean): void }>();

const HERE = 'Wir sind hier';
const root = ref<HTMLElement | null>(null);
const canvas = document.createElement('canvas').getContext('2d')!;
/** Changes when the fonts are there and names can be measured. */
const font = ref('');

onMounted(async () => {
  await document.fonts.ready;
  if (root.value) font.value = getComputedStyle(root.value).fontFamily;
});

/** In letter heights. */
function widthOf(text: string): number {
  canvas.font = `700 100px ${font.value}`;
  return canvas.measureText(text).width / 100 * 1.02;
}

// The height of the whole slide; the map fills about 70 percent of it.
const slideHeight = computed(() => props.height / 0.7);

const layout = computed(() => {
  if (!font.value) return null;
  const inset = slideHeight.value * 0.025;
  const {inside, outside} = inPicture(props.far, props, inset);
  const places = [...props.places, ...inside];
  const far = atEdge(outside, props, props.venue, inset);
  const items: LabelItem[] = [
    ...places.map((place) => ({
      key: place.name,
      anchor: props.project(place.point),
      widths: place.teams.map((team) => widthOf(team.name)),
      header: props.showTown ? widthOf(place.name) : 0,
    })),
    ...far.map(({place, at, text}) => ({
      key: place.name,
      anchor: at,
      widths: place.teams.map((team) => widthOf(team.name)),
      header: widthOf(text),
    })),
  ];
  const venue = props.venue ? props.project(props.venue) : null;
  if (venue) items.push({key: '', anchor: venue, widths: [widthOf(HERE) - LOGO], header: 0, first: true});

  const dot = slideHeight.value * 0.022;
  const dots: Box[] = items.filter(({key}) => key).map(({anchor}) => ({x: anchor.x - dot / 2, y: anchor.y - dot / 2, w: dot, h: dot}));
  if (venue) dots.push({x: venue.x - slideHeight.value * 0.017, y: venue.y - slideHeight.value * 0.05, w: slideHeight.value * 0.034, h: slideHeight.value * 0.05});
  // The credit in the corner.
  dots.push({x: props.width - slideHeight.value * 0.24, y: props.height - slideHeight.value * 0.022, w: slideHeight.value * 0.24, h: slideHeight.value * 0.022});

  const result = layoutLabels(items, {
    width: props.width,
    height: props.height,
    obstacles: dots,
    largest: slideHeight.value * 0.032,
    smallest: slideHeight.value * 0.019,
  });
  const all = new Map([...props.places, ...props.far].map((place) => [place.name, place]));
  const headers = new Map(far.map(({place, text}) => [place.name, text]));
  return {
    ...result,
    places,
    far,
    venue,
    labels: items.map((item, index) => {
      const place = all.get(item.key);
      return {
        ...item,
        placed: result.labels[index],
        teams: place?.teams ?? [],
        text: headers.get(item.key) ?? (props.showTown ? place?.name : ''),
      };
    }),
  };
});

watch(() => layout.value?.complete, (complete) => {
  if (complete !== undefined) emit('complete', complete);
}, {immediate: true});
</script>

<template>
  <div ref="root" class="map-labels"
       :style="{ fontSize: `${layout?.letter ?? 16}px`, '--row': `${ROW}em`, '--pad-x': `${PADDING.x}em`, '--pad-y': `${PADDING.y}em`, '--gap': `${COLUMN_GAP}em` }">
    <template v-if="layout">
      <svg class="map-labels__lines" :viewBox="`0 0 ${width} ${height}`">
        <template v-for="{key, anchor, placed} in layout.labels" :key="key">
          <line v-if="placed" :x1="anchor.x" :y1="anchor.y" :x2="placed.tip.x" :y2="placed.tip.y"/>
        </template>
      </svg>
      <span v-for="place in layout.places" :key="place.name" class="map-labels__dot"
            :style="{ left: `${project(place.point).x}px`, top: `${project(place.point).y}px` }"></span>
      <i v-for="{place, at, angle} in layout.far" :key="place.name" class="bi bi-arrow-right-circle-fill map-labels__arrow" aria-hidden="true"
         :style="{ left: `${at.x}px`, top: `${at.y}px`, '--angle': `${angle}deg` }"></i>
      <VenuePin v-if="layout.venue" :at="layout.venue"/>
      <template v-for="{key, placed, teams, text} in layout.labels" :key="key">
        <div v-if="placed" class="map-labels__label" :class="{ 'map-labels__label--venue': !key }"
             :style="{ left: `${placed.box.x}px`, top: `${placed.box.y}px`, width: `${placed.box.w}px`, height: `${placed.box.h}px` }">
          <template v-if="key">
            <div v-if="text" class="map-labels__town">{{ text }}</div>
            <div class="map-labels__teams" :style="{ gridTemplateRows: `repeat(${placed.rows}, var(--row))` }">
              <span v-for="(team, index) in teams.slice(0, placed.shown)" :key="index" class="map-labels__team">
                <img :src="team.logo" :alt="team.logoAlt"/>{{ team.name }}
              </span>
              <span v-if="placed.shown < teams.length" class="map-labels__team">
                {{ placed.shown ? `+ ${teams.length - placed.shown} weitere` : `${teams.length} Teams` }}
              </span>
            </div>
          </template>
          <template v-else>{{ HERE }}</template>
        </div>
      </template>
    </template>
  </div>
</template>

<style scoped>
.map-labels {
  position: absolute;
  inset: 0;
  color: #0f172a;
  line-height: var(--row);
}

.map-labels__lines {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  stroke: #0f172a;
  stroke-width: 0.25cqh;
}

.map-labels__dot {
  position: absolute;
  box-sizing: border-box;
  width: 2.2cqh;
  height: 2.2cqh;
  border: 0.4cqh solid #fff;
  border-radius: 50%;
  background: #f78b1f;
  box-shadow: 0 0 0 0.2cqh #0f172a;
  transform: translate(-50%, -50%);
}

.map-labels__arrow {
  position: absolute;
  color: #0f172a;
  font-size: 3.6cqh;
  line-height: 1;
  transform: translate(-50%, -50%) rotate(var(--angle));
}

.map-labels__arrow::before {
  border-radius: 50%;
  background: #fff;
}

.map-labels__label {
  position: absolute;
  box-sizing: border-box;
  padding: var(--pad-y) var(--pad-x);
  border-radius: 0.25em;
  background: #fff;
  box-shadow: 0 0.1em 0.35em rgba(15, 23, 42, 0.35);
  font-weight: 700;
  white-space: nowrap;
}

.map-labels__label--venue {
  background: #111;
  color: #fff;
}

.map-labels__town {
  overflow: hidden;
  color: #475569;
  font-weight: 400;
  text-overflow: ellipsis;
}

.map-labels__teams {
  display: grid;
  grid-auto-flow: column;
  column-gap: var(--gap);
}

.map-labels__team {
  font-weight: 700;
  display: flex;
  align-items: center;
}

.map-labels__team img {
  flex-shrink: 0;
  width: 1.25em;
  height: 1.25em;
  margin-right: 0.35em;
  object-fit: contain;
}
</style>
