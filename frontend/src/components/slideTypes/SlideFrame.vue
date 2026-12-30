<script setup lang="ts">
import {computed, inject, ref} from 'vue';
import type {SlideContent} from '@/models/slideContent';
import {canShowEventLogos, canShowSeasonLogo, defaultHeading, hasFrame, programLogoStem} from '@/models/slideFrame';
import {useSlideFrame} from '@/composables/useSlideFrame';
import {imageUrl, programLogoSrc} from '@/utils/images';
import {livestreamKey} from './livestream';

/**
 * The frame around the content of a slide: background, heading, season logo and the footer with the logos.
 * Free slides have a heading only if one is entered, and the content of a website covers everything.
 * All sizes are relative to the frame, so it looks the same on a display, in a thumbnail and in the editor.
 */
const props = defineProps<{
  content: SlideContent
  type: string
  eventId: number
  /** Changes with the content, for example the round of the results. */
  subtitle?: string
  /** Replaces the default of the type if the content turns out different. */
  defaultHeading?: string
  /** Instead of the saved logos of the event. */
  logos?: string[]
  /** Just the logo of HANDS on TECHNOLOGY, to lay it over the elements in the editor. */
  onlyLogo?: boolean
}>();

const frame = useSlideFrame(props.eventId);
const livestream = inject(livestreamKey, ref(false));
const transparent = computed(() => livestream.value || props.onlyLogo);
const framed = computed(() => hasFrame(props.type));
const isWebsite = computed(() => props.type === 'UrlSlideContent');
/** The welcome slide has its heading as large text in the middle. */
const heading = computed(() => props.type === 'WelcomeSlideContent' ? '' : props.content?.heading || props.defaultHeading || defaultHeading(props.type, props.content));
const programLogo = computed(() => {
  const stem = programLogoStem(props.type);
  return stem ? programLogoSrc({logo_stem: stem}) : null;
});
const seasonLogo = computed(() => props.content?.showSeasonLogo && canShowSeasonLogo(props.type) ? frame.value.season_logo : null);
const eventLogos = computed(() => props.content?.showEventLogos && !transparent.value && canShowEventLogos(props.type) ? props.logos ?? frame.value.logos : []);
</script>

<template>
  <div class="slide-frame" :class="{ 'slide-frame--free': !framed, 'slide-frame--transparent': transparent && !isWebsite }">
    <img v-if="!isWebsite && !transparent && frame.background" :src="frame.background" alt="" class="slide-frame__background"/>
    <slot name="elements"/>

    <header v-if="!isWebsite && !onlyLogo" class="slide-frame__header">
      <img v-if="programLogo" :src="programLogo" alt="" class="slide-frame__program-logo"/>
      <div class="slide-frame__titles">
        <h1 v-if="heading" class="slide-frame__heading" :class="{ 'slide-frame__heading--single': props.subtitle }">{{ heading }}</h1>
        <p v-if="props.subtitle" class="slide-frame__subtitle">{{ props.subtitle }}</p>
      </div>
      <img v-if="seasonLogo" :src="seasonLogo" alt="" class="slide-frame__season-logo"/>
    </header>

    <main v-if="(framed || isWebsite) && !onlyLogo" class="slide-frame__content">
      <slot/>
    </main>

    <footer v-if="!isWebsite" class="slide-frame__footer" :class="{ 'slide-frame__footer--strip': eventLogos.length }">
      <div v-if="eventLogos.length" class="slide-frame__event-logos" :style="{ '--logo-count': eventLogos.length }">
        <img v-for="logo in eventLogos" :key="logo" :src="logo" alt=""/>
      </div>
      <img :src="imageUrl('/flow/hot.png')" alt="" class="slide-frame__hot-logo"/>
    </footer>
  </div>
</template>

<style scoped>
.slide-frame {
  position: absolute;
  inset: 0;
  overflow: hidden;
  isolation: isolate;
  container-type: size;
  display: flex;
  flex-direction: column;
  background: #f1f5f9;
  color: #0f172a;
  line-height: 1.5;
}

.slide-frame--transparent {
  background: none;
}

.slide-frame__background {
  position: absolute;
  inset: 0;
  z-index: 0;
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.slide-frame__header {
  position: relative;
  z-index: 10;
  display: flex;
  flex: 0 0 17cqh;
  align-items: center;
  gap: 2cqw;
  min-height: 0;
  padding: 0 3cqw;
}

.slide-frame__program-logo {
  flex-shrink: 0;
  width: 14cqh;
  height: 14cqh;
  border-radius: 1.6cqh;
  background: rgba(255, 255, 255, 0.95);
  object-fit: contain;
}

.slide-frame__titles {
  flex: 1;
  min-width: 0;
  text-shadow: 0 0 1.2cqh #fff, 0 0 2.4cqh #fff;
}

.slide-frame__heading {
  display: -webkit-box;
  margin: 0;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  font-size: min(6cqh, 7cqw);
  font-weight: 700;
  line-height: 1.15;
}

.slide-frame__heading--single {
  -webkit-line-clamp: 1;
}

.slide-frame__subtitle {
  margin: 0;
  overflow: hidden;
  font-size: 3cqh;
  font-weight: 700;
  line-height: 1.3;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: #334155;
}

.slide-frame__season-logo {
  flex-shrink: 0;
  height: 15cqh;
  max-width: 32cqw;
  object-fit: contain;
  object-position: right center;
}

.slide-frame__content {
  position: relative;
  z-index: 10;
  flex: 1;
  min-height: 0;
  padding: 0 3cqw 2cqh;
}

.slide-frame--free > .slide-frame__content {
  padding: 0;
}

.slide-frame__footer {
  position: relative;
  z-index: 30;
  display: flex;
  flex: 0 0 11cqh;
  align-items: center;
  justify-content: flex-end;
  gap: 3cqw;
  margin-top: auto;
  padding: 0 3cqw;
  pointer-events: none;
}

.slide-frame__footer--strip {
  background: rgba(255, 255, 255, 0.94);
}

/*
 * Without other logos the logo has a white box of its own but stays exactly where it is.
 * So it does on a free slide, where the elements may cover the strip, but never this logo.
 * The image has a transparent margin, so the box may end inside it and leave some background below.
 */
.slide-frame__footer:not(.slide-frame__footer--strip) .slide-frame__hot-logo,
.slide-frame--free .slide-frame__hot-logo {
  box-sizing: content-box;
  margin-right: -0.4cqh;
  padding: 0.5cqh 0.4cqh;
  background: #fff;
  clip-path: inset(0.8cqh 0 round 1.2cqh);
}

/* The elements of a free slide have 40. */
.slide-frame--free > .slide-frame__footer {
  z-index: auto;
}

.slide-frame--free .slide-frame__hot-logo {
  position: relative;
  z-index: 50;
}

/* One row of equal height; too many logos shrink together. */
.slide-frame__event-logos {
  display: flex;
  flex: 1;
  align-items: center;
  justify-content: flex-end;
  gap: min(2.5cqw, 12cqw / var(--logo-count));
  min-width: 0;
}

.slide-frame__event-logos img {
  flex: 0 1 auto;
  min-width: 0;
  max-width: 22cqw;
  height: 7.5cqh;
  object-fit: contain;
}

.slide-frame__hot-logo {
  flex-shrink: 0;
  width: auto;
  max-width: none;
  height: 10cqh;
}
</style>
