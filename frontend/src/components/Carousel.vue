<script setup lang="ts">
import {onMounted, onUnmounted, ref, shallowRef, watch} from "vue";
import SlideContentRenderer from "./slideTypes/SlideContentRenderer.vue";
import {Slide} from "../models/slide.js";
import axios from "axios";
import {useAutoHideCursor} from "../composables/useAutoHideCursor";
import {beatDisplay, isPlannerPreview} from "@/utils/usageCapture";
import {setPreviewClock} from "@/components/slideTypes/publicPlan/usePlanAction";

// TODO Socket injector
/*
const socket = inject('websocket');
socket.registerClient();
socket.addListener((msg) => {
  if (msg.type === 'pushSlide') {
    slide.value = Slide.fromObject(msg.slide);
    showSlide.value = true
  }
}); */

const props = defineProps<{
  eventId: number
  /** Number of the screen; the plain link is screen 1. */
  screen?: string
}>();

const plannerPreview = isPlannerPreview();
// The small live preview in the slideshow settings has no room for it.
const showTestClock = plannerPreview && window.self === window.top;
const clockMode = ref<'current' | 'override'>('current');
const previewTime = ref('');

function onPreviewTime(event: Event) {
  previewTime.value = (event.target as HTMLInputElement).value;
  if (clockMode.value === 'override') {
    setPreviewClock(previewTime.value || null);
  }
}

watch(clockMode, (mode) => {
  setPreviewClock(mode === 'override' ? (previewTime.value || null) : null);
});

type SlideEntry = {key: string, source: string, slide: Slide}

const slideshow = ref(null)
const entries = shallowRef<SlideEntry[]>([])
const currentId = ref<number | null>(null)

const container = ref<HTMLElement>(null);
const renderers = new Map<number, any>();

useAutoHideCursor(container, 3000);

let heartbeatTimer: ReturnType<typeof setInterval> | null = null

function beat() {
  beatDisplay(+props.eventId)
}

function onVisibility() {
  if (document.visibilityState === 'visible') beat()
}

function startHeartbeat() {
  if (isPlannerPreview()) return
  beat()
  heartbeatTimer = setInterval(beat, 300000)
  document.addEventListener('visibilitychange', onVisibility)
}

function stopHeartbeat() {
  if (heartbeatTimer) {
    clearInterval(heartbeatTimer)
    heartbeatTimer = null
  }
  document.removeEventListener('visibilitychange', onVisibility)
  if (!isPlannerPreview() && document.visibilityState === 'visible') beat()
}

/** The editor previews one slideshow; a display shows what is chosen for its screen. */
const previewShowId = plannerPreview ? Number(new URLSearchParams(window.location.search).get('show')) || null : null
const screenUrl = `/carousel/${props.eventId}/screens/${props.screen ?? 1}`

let requestNo = 0

async function loadShow() {
  if (previewShowId) {
    const {data} = await axios.get(`/carousel/${props.eventId}/slideshows`)
    return data.find((show) => show.id === previewShowId) ?? null
  }
  const {data} = await axios.get(screenUrl)
  return data.slideshow
}

/** A slide with unchanged content keeps its key and stays as it is; a changed one is built anew. */
function toEntry(raw: any, previous?: SlideEntry): SlideEntry {
  const slide = Slide.fromObject(raw)
  if (previous && previous.source === raw.content && previous.slide.type === raw.type) {
    slide.content = previous.slide.content
    return {...previous, slide}
  }
  return {key: `${raw.id}-${requestNo}`, source: raw.content, slide}
}

/** The slide to show after a reload: the same one, or if it is gone the next one that is left. */
function slideToKeep(before: SlideEntry[], after: SlideEntry[]): number | null {
  const index = Math.max(0, before.findIndex((entry) => entry.slide.id === currentId.value))
  const candidates = [...before.slice(index), ...before.slice(0, index)]
  const kept = candidates.find((entry) => after.some((other) => other.slide.id === entry.slide.id))
  return (kept ?? after[0])?.slide.id ?? null
}

async function fetchSlides() {
  const no = ++requestNo
  const show = await loadShow()
  if (no !== requestNo) return
  const before = show?.id === slideshow.value?.id ? entries.value : []
  const after = (show?.slides ?? []).map((raw) => toEntry(raw, before.find((entry) => entry.slide.id === raw.id)))
  currentId.value = slideToKeep(before, after)
  entries.value = after
  slideshow.value = show
}

async function checkScreen() {
  const {data} = await axios.get(`${screenUrl}/state`)
  const show = slideshow.value
  if (data.slideshow_id !== (show?.id ?? null) || data.version !== (show?.version ?? null)) await fetchSlides()
}

function step(by: number) {
  const count = entries.value.length
  if (!count) return
  const index = entries.value.findIndex((entry) => entry.slide.id === currentId.value)
  currentId.value = entries.value[(index + by + count) % count].slide.id
}

const nextSlide = () => step(1)
const prevSlide = () => step(-1)

function handleKeyDown(event) {
  const wrapper = renderers.get(currentId.value);
  if (!wrapper) return;

  const direction = event.key === 'ArrowRight' ? 'right' : event.key === 'ArrowLeft' ? 'left' : null;
  if (!direction) return;

  let handled = false;
  if (typeof wrapper.handleArrow === 'function') {
    handled = wrapper.handleArrow(direction);
  }

  if (!handled) {
    if (direction === 'right') {
      nextSlide();
    } else if (direction === 'left') {
      prevSlide();
    }
  }
}

const SCREEN_CHECK_MS = 10 * 1000
let refreshTimer: ReturnType<typeof setInterval> | undefined

// Without network the display keeps showing what it has.
const keepShowing = (e: unknown) => console.error('Slideshow could not be loaded:', e)

function startFetchingSlides() {
  // A preview has no screen to ask for the version, so it loads the slides; unchanged ones stay as they are.
  const refresh = previewShowId ? fetchSlides : checkScreen
  refreshTimer = setInterval(() => refresh().catch(keepShowing), SCREEN_CHECK_MS)
}

onUnmounted(() => clearInterval(refreshTimer))

onMounted(startFetchingSlides)
onMounted(() => fetchSlides().catch(keepShowing))
onMounted(startHeartbeat)

onMounted(() => window.addEventListener('keydown', handleKeyDown));
onUnmounted(() => window.removeEventListener('keydown', handleKeyDown));
onUnmounted(stopHeartbeat);

</script>

<template>
  <div v-if="entries.length" ref="container" id="container" class="h-screen w-full">
    <!-- Another slideshow starts from scratch, with its own timers -->
    <div :key="slideshow.id" class="contents">
      <SlideContentRenderer
          v-for="{key, slide} in entries" :key="key" v-show="slide.id === currentId"
          :ref="(el) => el ? renderers.set(slide.id, el) : renderers.delete(slide.id)"
          :slide="slide" :preview="false" :eventId="+props.eventId" :visible="slide.id === currentId"
          :defaultTransitionTime="slideshow.transition_time" @next="nextSlide"/>
    </div>
    <fieldset v-if="showTestClock" class="test-clock">
      <legend>Test-Uhrzeit</legend>
      <label>
        <input type="radio" name="test-clock" value="current" v-model="clockMode"/>
        Aktuelle Zeit
      </label>
      <label>
        <input type="radio" name="test-clock" value="override" v-model="clockMode"/>
        Übersteuern
        <input
            type="time"
            :value="previewTime"
            :disabled="clockMode !== 'override'"
            @change="onPreviewTime"
        />
      </label>
    </fieldset>
  </div>
</template>

<style scoped>
.hide-cursor {
  cursor: none;
}

footer {
  background-color: white;
  width: 100%;
  height: 10vh;
  position: fixed;
  z-index: 10000;
  bottom: 0;
  display: flex;
  align-items: center;
  justify-content: space-evenly;
}

footer div {
  padding-left: 2rem;
  padding-right: 2rem;
}

footer img {
  max-height: 9vh;
}

.test-clock {
  position: fixed;
  right: 1rem;
  bottom: 1rem;
  z-index: 10001;
  display: flex;
  align-items: center;
  gap: 0.75rem;
  margin: 0;
  padding: 0.5rem 0.75rem;
  border: 0;
  background: white;
  border-radius: 0.5rem;
  box-shadow: 0 2px 8px rgba(0, 0, 0, 0.2);
}

.test-clock legend {
  padding: 0 0.25rem;
}

.test-clock label {
  display: flex;
  align-items: center;
  gap: 0.35rem;
}

.test-clock input[type="time"]:disabled {
  opacity: 0.45;
}
</style>
