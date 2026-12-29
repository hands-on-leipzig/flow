<script setup lang="ts">
import {computed} from 'vue';
import type {SlideContent} from '@/models/slideContent';
import {useSlideFrame} from '@/composables/useSlideFrame';
import {imageUrl} from '@/utils/images';

/**
 * The frame around the content of a slide: background and logos.
 * All sizes are relative to the frame, so it looks the same on a display, in a thumbnail and in the editor.
 */
const props = defineProps<{
  content: SlideContent
  type: string
  eventId: number
}>();

const frame = useSlideFrame(props.eventId);
const isWebsite = computed(() => props.type === 'UrlSlideContent');
const seasonLogo = computed(() => props.content?.showSeasonLogo ? frame.value.season_logo : null);
</script>

<template>
  <div class="slide-frame">
    <img v-if="!isWebsite && frame.background" :src="frame.background" alt="" class="slide-frame__background"/>
    <slot/>
    <img v-if="seasonLogo" :src="seasonLogo" alt="" class="slide-frame__season-logo"/>
    <img v-if="!isWebsite" :src="imageUrl('/flow/hot.png')" alt="" class="slide-frame__hot-logo"/>
  </div>
</template>

<style scoped>
.slide-frame {
  position: absolute;
  inset: 0;
  overflow: hidden;
  isolation: isolate;
  container-type: size;
  background: #f1f5f9;
  line-height: 1.5;
}

.slide-frame__background {
  position: absolute;
  inset: 0;
  z-index: 0;
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.slide-frame__season-logo,
.slide-frame__hot-logo {
  position: absolute;
  z-index: 50;
  max-width: none;
  object-fit: contain;
  pointer-events: none;
}

.slide-frame__season-logo {
  top: 1cqh;
  left: 50%;
  height: 23cqh;
  max-width: 40cqw;
  transform: translateX(-50%);
}

.slide-frame__hot-logo {
  right: 3cqw;
  bottom: 5cqh;
  height: 10cqh;
}
</style>
