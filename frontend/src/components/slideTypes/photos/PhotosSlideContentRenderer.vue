<script setup lang="ts">
import {computed, inject, nextTick, onMounted, onUnmounted, ref, watch} from "vue";
import type {PhotosSlideContent, SlidePhoto} from "@/models/photosSlideContent";
import {slidesPaused} from "../slidePause";
import {slideSecondsKey} from "../slideSeconds";
import {markShown, nextRound} from "./photoRounds";

/** Shows some photos per turn. The last picture stays for the display time of the slide. */
const props = defineProps<{
  content: PhotosSlideContent,
  preview: boolean,
  eventId: number,
  visible?: boolean,
}>();
const emit = defineEmits<{ next: [] }>();

const TILES = 4;
const collage = computed(() => props.content.layout === 'collage');
/** A collage exchanges one of its photos at a time, so it moves on sooner. */
const stepSeconds = computed(() => collage.value ? 3.5 : 6);
const slideSeconds = inject(slideSecondsKey, ref(15));

const key = [props.eventId, props.content.layout, props.content.photoIds?.join() ?? 'all'].join('|');
const round = ref<SlidePhoto[]>(props.content.photos.slice(0, TILES));
const step = ref(0);
const steps = computed(() => collage.value ? Math.max(1, round.value.length - TILES + 1) : round.value.length);

const photo = computed(() => round.value[step.value]);
const tiles = computed(() => {
  const result = round.value.slice(0, TILES);
  for (let i = 0; i < step.value; i++) result[i % TILES] = round.value[TILES + i];
  return result;
});

function startRound() {
  round.value = nextRound(key, props.content.photos, collage.value ? TILES : 1);
  step.value = 0;
  // Loaded ahead, so that a photo is there when its turn comes.
  round.value.forEach(({url}) => {
    new Image().src = url;
  });
}

let timer: ReturnType<typeof setTimeout> | undefined;

/** Shows the current step for its time. */
function run() {
  clearTimeout(timer);
  if (!props.visible || props.preview || !round.value.length) return;
  markShown(key, collage.value ? tiles.value : [photo.value]);
  if (slidesPaused.value) return;

  const last = step.value >= steps.value - 1;
  const seconds = last ? Math.max(slideSeconds.value, stepSeconds.value) : stepSeconds.value;
  timer = setTimeout(async () => {
    if (!last) {
      step.value++;
      run();
      return;
    }
    emit('next');
    // Still shown because it is the only slide.
    await nextTick();
    if (props.visible) begin();
  }, seconds * 1000);
}

function begin() {
  startRound();
  run();
}

watch(() => props.visible, (visible) => visible ? begin() : clearTimeout(timer));
watch([slidesPaused, slideSeconds], run);
onMounted(() => {
  if (props.visible && !props.preview) begin();
});
onUnmounted(() => clearTimeout(timer));

function handleArrow(direction: 'left' | 'right'): boolean {
  const target = step.value + (direction === 'right' ? 1 : -1);
  if (target < 0 || target >= steps.value) return false;
  step.value = target;
  run();
  return true;
}

defineExpose({handleArrow});
</script>

<template>
  <div v-if="!round.length" class="photos photos--empty">Noch keine Fotos</div>
  <div v-else-if="collage" class="photos photos--collage" :data-count="tiles.length">
    <div v-for="(tile, index) in tiles" :key="index" class="photos__tile">
      <Transition name="photo">
        <img :key="tile.id" :src="tile.url" alt="" class="photos__cover"/>
      </Transition>
    </div>
  </div>
  <div v-else class="photos photos--single" :class="{ 'photos--still': preview }">
    <Transition name="photo">
      <div :key="photo.id" class="photos__one">
        <img :src="photo.url" alt="" class="photos__cover photos__blur"/>
        <img :src="photo.url" alt="" class="photos__whole"/>
      </div>
    </Transition>
  </div>
</template>

<style scoped>
.photos {
  position: relative;
  height: 100%;
}

.photos--empty {
  display: flex;
  align-items: center;
  justify-content: center;
  border-radius: 1.6cqh;
  background: rgba(255, 255, 255, 0.95);
  font-size: 5cqh;
}

.photos--single,
.photos__tile {
  overflow: hidden;
  border-radius: 1.6cqh;
  background: #0f172a;
  box-shadow: 0 2px 12px rgba(15, 23, 42, 0.25);
}

.photos__one,
.photos__cover,
.photos__whole {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
}

.photos__cover {
  object-fit: cover;
}

.photos__blur {
  filter: blur(3cqh) brightness(0.7);
  transform: scale(1.15);
}

/* Grows into its full size, so the whole photo can always be seen. */
.photos__whole {
  object-fit: contain;
  animation: photo-grow 9s ease-out both;
}

.photos--still .photos__whole {
  animation: none;
}

@keyframes photo-grow {
  from {
    transform: scale(0.93);
  }
}

.photos--collage {
  display: grid;
  grid-template-columns: 3fr 2fr 2fr;
  grid-template-rows: minmax(0, 1fr) minmax(0, 1fr);
  gap: 1.4cqh;
}

.photos__tile {
  position: relative;
}

.photos__tile:nth-child(1),
.photos__tile:nth-child(3) {
  grid-row: span 2;
}

.photos--collage[data-count='1'] {
  grid-template-columns: 1fr;
}

.photos--collage[data-count='2'] {
  grid-template-columns: 1fr 1fr;
}

.photos--collage[data-count='2'] .photos__tile {
  grid-row: span 2;
}

.photos--collage[data-count='3'] {
  grid-template-columns: 3fr 2fr;
}

.photos--collage[data-count='3'] .photos__tile:nth-child(3) {
  grid-row: auto;
}

/* Tile 2 and 4 share the middle column. */
.photos--collage[data-count='4'] .photos__tile:nth-child(3) {
  grid-area: 1 / 3 / span 2;
}

.photos--collage[data-count='4'] .photos__tile:nth-child(4) {
  grid-area: 2 / 2;
}

.photo-enter-active {
  z-index: 1;
  transition: opacity 1s ease;
}

/* The old photo stays below until the new one covers it. */
.photo-leave-active {
  transition: opacity 0.1s linear 1s;
}

.photo-enter-from,
.photo-leave-to {
  opacity: 0;
}

@media (prefers-reduced-motion: reduce) {
  .photos__whole {
    animation: none;
  }
}

@container (max-aspect-ratio: 1/1) {
  .photos--collage,
  .photos--collage[data-count] {
    grid-template-columns: 1fr 1fr;
  }

  .photos--collage[data-count] .photos__tile {
    grid-area: auto;
  }
}
</style>
