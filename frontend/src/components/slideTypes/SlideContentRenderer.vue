<script setup lang="ts">
import {computed, nextTick, onMounted, onUnmounted, provide, watch, ref} from 'vue';
import ImageSlideContentRenderer from './ImageSlideContentRenderer.vue';
import RobotGameSlideContentRenderer from './robotGame/RobotGameSlideContentRenderer.vue';
import {ImageSlideContent} from "../../models/imageSlideContent.js";
import {advancesByItself, Slide} from "../../models/slide.js";
import {RobotGameSlideContent} from "../../models/robotGameSlideContent.js";
import FutureGameSlideContentRenderer from './futureGame/FutureGameSlideContentRenderer.vue';
import {FutureGameSlideContent} from "@/models/futureGameSlideContent";
import {UrlSlideContent} from "../../models/urlSlideContent.js";
import UrlSlideContentRenderer from "./UrlSlideContentRenderer.vue";
import {FabricSlideContent} from "../../models/fabricSlideContent.js";
import {PublicPlanUpcomingSlideContent} from '@/models/publicPlanUpcomingSlideContent';
import PublicPlanUpcomingSlideContentRenderer
  from '@/components/slideTypes/publicPlan/PublicPlanUpcomingSlideContentRenderer.vue';
import {TeamsMapSlideContent} from "../../models/teamsMapSlideContent";
import TeamsMapSlideContentRenderer from "./teams/TeamsMapSlideContentRenderer.vue";
import {TeamsTableSlideContent} from "../../models/teamsTableSlideContent";
import TeamsTableSlideContentRenderer from "./teams/TeamsTableSlideContentRenderer.vue";
import {PublicPlanNextEventSlideContent} from "../../models/publicPlanNextEventSlideContent";
import PublicPlanNextEventSlideContentRenderer from "./publicPlan/PublicPlanNextEventSlideContentRenderer.vue";
import WelcomeSlideContentRenderer from "./event/WelcomeSlideContentRenderer.vue";
import SeasonSlideContentRenderer from "./event/SeasonSlideContentRenderer.vue";
import HostSlideContentRenderer from "./event/HostSlideContentRenderer.vue";
import AboutHotSlideContentRenderer from "./event/AboutHotSlideContentRenderer.vue";
import TeamNumbersSlideContentRenderer from "./event/TeamNumbersSlideContentRenderer.vue";
import QrSlideContentRenderer from "./event/QrSlideContentRenderer.vue";
import PartnersSlideContentRenderer from "./event/PartnersSlideContentRenderer.vue";
import SurveySlideContentRenderer from "./event/SurveySlideContentRenderer.vue";
import PhotosSlideContentRenderer from "./photos/PhotosSlideContentRenderer.vue";
import {slidesPaused} from "./slidePause";
import {slideSecondsKey} from "./slideSeconds";
import SlideFrame from "./SlideFrame.vue";
import SlideElements from "./SlideElements.vue";

const props = withDefaults(defineProps<{
  slide: Slide,
  preview: boolean,
  eventId: number,
  defaultTransitionTime?: number
  visible?: boolean
  /** Shown in the footer instead of the saved logos of the event. */
  footerLogos?: string[]
}>(), {
  preview: false,
  visible: false,
});

// Emit: go to the next slide
const emit = defineEmits<{ (e: 'next'): void }>();

const renderer = ref(null);
const root = ref<HTMLElement | null>(null);

// A thumbnail is the slide of a display, scaled down.
const PREVIEW_WIDTH = 1280;
const size = ref({width: 0, height: 0});
let resizeObserver: ResizeObserver | null = null;

const stageStyle = computed(() => {
  const {width, height} = size.value;
  if (!props.preview || !width) return {width: '100%', height: '100%'};
  const scale = width / PREVIEW_WIDTH;
  return {width: `${PREVIEW_WIDTH}px`, height: `${height / scale}px`, transform: `scale(${scale})`};
});

const EVENT_RENDERERS = {
  WelcomeSlideContent: WelcomeSlideContentRenderer,
  SeasonSlideContent: SeasonSlideContentRenderer,
  HostSlideContent: HostSlideContentRenderer,
  AboutHotSlideContent: AboutHotSlideContentRenderer,
  TeamNumbersSlideContent: TeamNumbersSlideContentRenderer,
  QrPlanSlideContent: QrSlideContentRenderer,
  QrWifiSlideContent: QrSlideContentRenderer,
  SurveyTeamsSlideContent: SurveySlideContentRenderer,
  SurveyCoachesSlideContent: SurveySlideContentRenderer,
  PhotosSlideContent: PhotosSlideContentRenderer,
  PartnersSlideContent: PartnersSlideContentRenderer,
};

const componentName = computed(() => {
  const eventRenderer = EVENT_RENDERERS[props.slide.type];
  if (eventRenderer) return eventRenderer;
  const content = props.slide.content;
  if (content instanceof ImageSlideContent) {
    return ImageSlideContentRenderer;
  } else if (content instanceof RobotGameSlideContent) {
    return RobotGameSlideContentRenderer;
  } else if (content instanceof FutureGameSlideContent) {
    return FutureGameSlideContentRenderer;
  } else if (content instanceof UrlSlideContent) {
    return UrlSlideContentRenderer;
  } else if (content instanceof FabricSlideContent) {
    return null; // only own elements
  } else if (content instanceof PublicPlanUpcomingSlideContent) {
    return PublicPlanUpcomingSlideContentRenderer;
  } else if (content instanceof PublicPlanNextEventSlideContent) {
    return PublicPlanNextEventSlideContentRenderer;
  } else if (content instanceof TeamsMapSlideContent) {
    return TeamsMapSlideContentRenderer;
  } else if (content instanceof TeamsTableSlideContent) {
    return TeamsTableSlideContentRenderer;
  }
  console.warn("Missing renderer for slide content type:", content);
  return null;
});

// On a free slide they are the content and lie above everything, as in the editor.
// The map covers its whole area, so texts placed on it have to lie above.
const elementsLayer = computed(() => ({
  FabricSlideContent: 'z-40',
  TeamsMapSlideContent: 'z-20',
}[props.slide.type] ?? 'z-[1]'));

const useDefaultAdvance = computed(() => !advancesByItself(props.slide));

const displaySeconds = computed(() => props.slide.transition_time || props.defaultTransitionTime || 15);
provide(slideSecondsKey, displaySeconds);

watch([() => props.visible, slidesPaused], ([vis]) => {
  if (vis && useDefaultAdvance.value) {
    startAdvanceTimeout();
  } else {
    clearAdvanceTimeout();
  }
});

function handleArrow(direction: 'left' | 'right'): boolean {
  if (renderer.value?.handleArrow) {
    return renderer.value.handleArrow(direction);
  }
  return false;
}

defineExpose({handleArrow});

let advanceTimeout: any = null;

function clearAdvanceTimeout() {
  if (advanceTimeout) {
    clearTimeout(advanceTimeout);
    advanceTimeout = null;
  }
}

function startAdvanceTimeout() {
  clearAdvanceTimeout();
  if (props.preview || !useDefaultAdvance.value || slidesPaused.value) {
    return;
  }

  advanceTimeout = setTimeout(async () => {
    advanceTimeout = null;
    emit('next');
    // Still shown because it is the only slide: keep the clock running, others may be added.
    await nextTick();
    if (props.visible && !advanceTimeout && root.value) {
      startAdvanceTimeout();
    }
  }, displaySeconds.value * 1000);
}

onMounted(() => {
  if (props.preview) {
    resizeObserver = new ResizeObserver(([entry]) => {
      size.value = {width: entry.contentRect.width, height: entry.contentRect.height};
    });
    resizeObserver.observe(root.value!);
  }
  if (props.visible && !props.preview && useDefaultAdvance.value) {
    startAdvanceTimeout();
  }
});

onUnmounted(() => {
  resizeObserver?.disconnect();
  clearAdvanceTimeout();
});
</script>

<template>
  <div ref="root" class="relative w-full h-full overflow-hidden">
    <div class="absolute left-0 top-0 origin-top-left" :style="stageStyle">
      <SlideFrame :content="props.slide.content" :type="props.slide.type" :event-id="props.eventId" :logos="props.footerLogos"
                  :subtitle="renderer?.subtitle" :default-heading="renderer?.defaultHeading">
        <template #elements>
          <SlideElements v-if="props.slide.type !== 'UrlSlideContent'" :elements="props.slide.content.background"
                         :class="elementsLayer"/>
        </template>
        <component v-if="componentName" ref="renderer" :is="componentName" :content="props.slide.content" :type="props.slide.type"
                   :preview="props.preview" :eventId="props.eventId" :visible="props.visible"
                   @next="emit('next')"></component>
      </SlideFrame>
    </div>
  </div>
</template>
