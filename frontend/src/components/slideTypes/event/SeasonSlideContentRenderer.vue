<script setup lang="ts">
import {computed} from "vue";
import type {EventSlideContent} from "@/models/eventSlideContent";
import {seasonText} from "@/models/seasonTexts";
import {useSlideFrame} from "@/composables/useSlideFrame";

/** The logo of the season in large, and what the season is about. */
const props = defineProps<{ content: EventSlideContent, eventId: number }>();

const frame = useSlideFrame(props.eventId);
const paragraphs = computed(() => seasonText(props.content.season));
</script>

<template>
  <div class="season">
    <img v-if="frame.season_logo" :src="frame.season_logo" alt="" class="season__logo"/>
    <div class="season__text">
      <p v-for="paragraph in paragraphs" :key="paragraph">{{ paragraph }}</p>
    </div>
  </div>
</template>

<style scoped>
.season {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 4cqw;
  box-sizing: border-box;
  height: 100%;
  padding: 4cqh 4cqw;
  border-radius: 1.6cqh;
  background: rgba(255, 255, 255, 0.95);
  box-shadow: 0 2px 12px rgba(15, 23, 42, 0.12);
}

.season__logo {
  flex: none;
  width: 33cqw;
  max-height: 100%;
  object-fit: contain;
}

.season__text {
  display: flex;
  flex-direction: column;
  gap: 2.5cqh;
  min-width: 0;
  font-size: min(4.3cqh, 2.4cqw);
  line-height: 1.35;
}

.season__text p {
  margin: 0;
}

.season__text p:first-child {
  font-weight: 700;
}

@container (max-aspect-ratio: 1/1) {
  .season {
    flex-direction: column;
    gap: 5cqh;
  }

  .season__logo {
    width: 70cqw;
    max-height: 28cqh;
  }

  .season__text {
    font-size: min(3.2cqh, 4.6cqw);
    text-align: center;
  }
}
</style>
