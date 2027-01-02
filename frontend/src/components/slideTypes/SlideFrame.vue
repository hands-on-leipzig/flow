<script setup lang="ts">
import {computed, inject, ref} from 'vue';
import type {SlideContent} from '@/models/slideContent';
import {defaultHeading, FRAME_OPTIONS, hasFrame, isShown, programLogoStem} from '@/models/slideFrame';
import {useSlideFrame} from '@/composables/useSlideFrame';
import {imageUrl, programLogoSrc} from '@/utils/images';
import {livestreamKey} from './livestream';
import {slideshowFrame, slideshowFrameKey} from './slideshowFrame';

/**
 * The frame around the content of a slide: background, heading, season logo and the footer with the logos.
 * Free slides have a heading only if one is entered, and the content of a website covers everything.
 * Own elements lie above all of it except the logo of HANDS on TECHNOLOGY and the QR code, which has to stay readable.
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
  /** Just what lies above the elements, for the editor. */
  onlyTop?: boolean
}>();

const frame = useSlideFrame(props.eventId);
const livestream = inject(livestreamKey, ref(false));
const transparent = computed(() => livestream.value || props.onlyTop);
const framed = computed(() => hasFrame(props.type));
const isWebsite = computed(() => props.type === 'UrlSlideContent');
/** The welcome slide has its heading as large text in the middle. */
const heading = computed(() => props.type === 'WelcomeSlideContent' ? '' : props.content?.heading || props.defaultHeading || defaultHeading(props.type, props.content));
const programLogo = computed(() => {
  const stem = programLogoStem(props.type);
  return stem ? programLogoSrc({logo_stem: stem}) : null;
});
const inSlideshow = inject(slideshowFrameKey, () => slideshowFrame(() => null), true);
const [seasonLogoOption, eventLogosOption, qrCodeOption] = FRAME_OPTIONS;
const shows = (option: typeof FRAME_OPTIONS[number]) => isShown(option, props.type, props.content, inSlideshow.value);
const seasonLogo = computed(() => shows(seasonLogoOption) ? frame.value.season_logo : null);
const eventLogos = computed(() => !transparent.value && shows(eventLogosOption) ? props.logos ?? frame.value.logos : []);
const qrCode = computed(() => !livestream.value && shows(qrCodeOption) ? frame.value.qr_code : null);
</script>

<template>
  <div class="slide-frame" :class="{ 'slide-frame--free': !framed, 'slide-frame--transparent': transparent && !isWebsite }">
    <img v-if="!isWebsite && !transparent && frame.background" :src="frame.background" alt="" class="slide-frame__background"/>
    <slot name="elements"/>

    <header v-if="!isWebsite && !onlyTop" class="slide-frame__header">
      <img v-if="programLogo" :src="programLogo" alt="" class="slide-frame__program-logo"/>
      <div class="slide-frame__titles">
        <h1 v-if="heading" class="slide-frame__heading" :class="{ 'slide-frame__heading--single': props.subtitle }">{{ heading }}</h1>
        <p v-if="props.subtitle" class="slide-frame__subtitle">{{ props.subtitle }}</p>
      </div>
      <img v-if="seasonLogo" :src="seasonLogo" alt="" class="slide-frame__season-logo"/>
    </header>

    <main v-if="(framed || isWebsite) && !onlyTop" class="slide-frame__content">
      <slot/>
    </main>

    <footer v-if="!isWebsite" class="slide-frame__footer" :class="{ 'slide-frame__footer--strip': eventLogos.length }">
      <img v-if="qrCode" :src="qrCode" alt="" class="slide-frame__qr-code"/>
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
 * The logo has a white box of its own but stays exactly where it is, because own elements may cover the strip.
 * The image has a transparent margin, so the box may end inside it and leave some background below.
 */
.slide-frame__hot-logo {
  position: relative;
  z-index: 50;
  box-sizing: content-box;
  margin-right: -0.4cqh;
  padding: 0.5cqh 0.4cqh;
  background: #fff;
  clip-path: inset(0.8cqh 0 round 1.2cqh);
}

/* As high as the white box of the logo on the right; own elements have 40. */
.slide-frame__qr-code {
  position: relative;
  z-index: 50;
  flex-shrink: 0;
  box-sizing: border-box;
  width: 9.4cqh;
  height: 9.4cqh;
  margin-right: auto;
  padding: 0.4cqh;
  border-radius: 1.2cqh;
  background: #fff;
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
