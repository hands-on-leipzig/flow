<script setup lang="ts">
import {onMounted, onUnmounted, ref} from 'vue';
import {StaticCanvas} from 'fabric';
import {loadSlideElements} from '@/utils/loadSlideElements';
import {slideElements} from '@/utils/slideElements';
import '@/components/slideEditor/textPanel';
import {SLIDE_HEIGHT, SLIDE_WIDTH} from '@/components/slideEditor/constants';

/** Texts, shapes and images placed on the slide in the editor, scaled to the largest 16:9 area. */
const props = defineProps<{
  /** Stored fabric JSON. */
  elements: unknown
}>();

const root = ref<HTMLElement | null>(null);
const canvasEl = ref<HTMLCanvasElement | null>(null);
const own = slideElements(props.elements);
const hasElements = own.objects.length > 0;

let canvas: StaticCanvas | null = null;
let resizeObserver: ResizeObserver | null = null;

onMounted(async () => {
  if (!hasElements) return;
  canvas = new StaticCanvas(canvasEl.value!, {width: SLIDE_WIDTH, height: SLIDE_HEIGHT});
  // Also fires when a hidden slide is shown.
  resizeObserver = new ResizeObserver(fit);
  resizeObserver.observe(root.value!);

  // Text is measured on load, so the fonts must be available first.
  await loadFonts();
  if (canvas) await loadSlideElements(canvas, own);
  canvas?.requestRenderAll();
});

onUnmounted(() => {
  resizeObserver?.disconnect();
  canvas?.dispose();
  canvas = null;
});

function fit() {
  const width = root.value?.clientWidth ?? 0;
  const height = root.value?.clientHeight ?? 0;
  if (!canvas || !width || !height) return;
  const zoom = Math.min(width / SLIDE_WIDTH, height / SLIDE_HEIGHT);
  canvas.setDimensions({width: Math.round(SLIDE_WIDTH * zoom), height: Math.round(SLIDE_HEIGHT * zoom)});
  canvas.setZoom(zoom);
  canvas.requestRenderAll();
}

async function loadFonts() {
  try {
    await Promise.all(['400 32px Uniform', '700 32px Uniform'].map(f => document.fonts.load(f)));
  } catch (e) {
    console.error('Font loading failed', e);
  }
}
</script>

<template>
  <div v-if="hasElements" ref="root" class="slide-elements">
    <canvas ref="canvasEl"></canvas>
  </div>
</template>

<style scoped>
.slide-elements {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  overflow: hidden;
  pointer-events: none;
}
</style>
