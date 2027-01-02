<script setup lang="ts">
import {onBeforeUnmount, onMounted, ref, shallowRef, watch} from "vue";
import L from "leaflet";
import "leaflet/dist/leaflet.css";
import type {Point} from "./teamLanes";
import type {Xy} from "./labelLayout";

/** A map that does not move. What lies on it comes through the slot, which gets the size and the position of every point. */
const props = defineProps<{
  /** What has to be visible. */
  focus: Point[]
}>();

export type MapView = {width: number, height: number, project: (point: Point) => Xy};

const container = ref<HTMLElement | null>(null);
const view = shallowRef<MapView | null>(null);
let map: L.Map | null = null;
let observer: ResizeObserver | null = null;

/** Closer than this, a single town fills the map and nobody sees where it is. */
const MAX_ZOOM = 11;

function show() {
  if (!map || !container.value?.clientWidth || !container.value.clientHeight || !props.focus.length) return;
  map.invalidateSize({animate: false});
  const {x: width, y: height} = map.getSize();
  map.fitBounds(L.latLngBounds(props.focus.map(({lat, lon}) => [lat, lon])), {
    padding: [width * 0.1, height * 0.12], maxZoom: MAX_ZOOM, animate: false,
  });
  const fixed = map;
  view.value = {width, height, project: ({lat, lon}) => fixed.latLngToContainerPoint([lat, lon])};
}

onMounted(() => {
  map = L.map(container.value!, {
    zoomControl: false, attributionControl: false, dragging: false, touchZoom: false, scrollWheelZoom: false,
    doubleClickZoom: false, boxZoom: false, keyboard: false, zoomAnimation: false, fadeAnimation: false,
    markerZoomAnimation: false, zoomSnap: 0.25,
  });
  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {maxZoom: 19}).addTo(map);
  // Also fires at the start and when a hidden slide is shown.
  observer = new ResizeObserver(show);
  observer.observe(container.value!);
});
watch(() => JSON.stringify(props.focus), show);
onBeforeUnmount(() => {
  observer?.disconnect();
  map?.remove();
  map = null;
});
</script>

<template>
  <div class="teams-map">
    <div ref="container" class="teams-map__tiles"></div>
    <div v-if="!focus.length" class="teams-map__empty"><slot name="empty"/></div>
    <div v-else-if="view" class="teams-map__layer"><slot v-bind="view"/></div>
    <span class="teams-map__source">© OpenStreetMap-Mitwirkende</span>
  </div>
</template>

<style scoped>
.teams-map {
  position: relative;
  box-sizing: border-box;
  width: 100%;
  height: 100%;
  min-height: 0;
  border: 0.8cqh solid #fff;
  border-radius: 1.6cqh;
  background: #e8ecec;
  box-shadow: 0 2px 12px rgba(15, 23, 42, 0.12);
  overflow: hidden;
  isolation: isolate;
}

.teams-map__tiles {
  position: absolute;
  inset: 0;
  z-index: 0;
  background: transparent;
  pointer-events: none;
  /* Calmer, so that the teams stand out. */
  filter: saturate(0.6) contrast(0.9) brightness(1.06);
}

/* A little larger than their place, otherwise lines show between the tiles at zoom levels in between. */
.teams-map__tiles :deep(.leaflet-tile) {
  width: 256.6px !important;
  height: 256.6px !important;
  /* Leaflet adds up overlapping tiles, which would make the edges white. */
  mix-blend-mode: normal !important;
}

.teams-map__layer {
  position: absolute;
  inset: 0;
  z-index: 1;
}

.teams-map__empty {
  position: absolute;
  inset: 0;
  z-index: 1;
  display: flex;
  align-items: center;
  justify-content: center;
  background: #f1f5f9;
  color: #475569;
  font-size: 3cqh;
  font-weight: 600;
}

.teams-map__source {
  position: absolute;
  right: 0;
  bottom: 0;
  z-index: 2;
  padding: 0.1cqh 0.6cqh;
  background: rgba(255, 255, 255, 0.8);
  color: #334155;
  font-size: 1.4cqh;
}
</style>
