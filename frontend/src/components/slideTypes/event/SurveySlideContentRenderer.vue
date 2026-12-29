<script setup lang="ts">
import {computed} from "vue";
import type {EventSlideContent} from "@/models/eventSlideContent";
import {imageUrl} from "@/utils/images";

/** Asks the teams or the coaches of Future 8+ to fill in a survey. The surveys are the same for all events. */
const props = defineProps<{
  content: EventSlideContent,
  type: string,
  preview: boolean,
  eventId: number,
}>();

/** The codes lead to https://forms.cloud.microsoft/e/ followed by the id of the form. */
const SURVEYS: Record<string, { salutation: string, qrcode: string }> = {
  // gHBcqsrWsd
  SurveyTeamsSlideContent: {salutation: 'Liebe Teams,', qrcode: '/flow/survey_future8_teams_qr.png'},
  // B83YqKGZnJ
  SurveyCoachesSlideContent: {salutation: 'Liebe Coaches,', qrcode: '/flow/survey_future8_coaches_qr.png'},
};

const survey = computed(() => SURVEYS[props.type]);
</script>

<template>
  <div class="survey" :class="{ 'survey--still': props.preview }">
    <div class="survey__call">
      <div class="survey__faces" aria-hidden="true">
        <svg viewBox="0 0 100 100" class="survey__face">
          <circle cx="50" cy="50" r="48" fill="#ffc845"/>
          <path d="M24 42q9-13 18 0M58 42q9-13 18 0" fill="none" stroke="#5b3a00" stroke-width="6" stroke-linecap="round"/>
          <path d="M24 55h52a26 26 0 0 1-52 0z" fill="#5b3a00"/>
          <path d="M36 74a18 14 0 0 1 28 0a26 26 0 0 1-28 0z" fill="#ff7a6b"/>
        </svg>
        <svg viewBox="0 0 100 100" class="survey__face">
          <circle cx="50" cy="50" r="48" fill="#51bfb4"/>
          <circle cx="33" cy="40" r="6.5" fill="#063f3a"/>
          <circle cx="67" cy="40" r="6.5" fill="#063f3a"/>
          <path d="M28 60q22 22 44 0" fill="none" stroke="#063f3a" stroke-width="6" stroke-linecap="round"/>
        </svg>
        <svg viewBox="0 0 100 100" class="survey__face">
          <circle cx="50" cy="50" r="48" fill="#f78b1f"/>
          <circle cx="33" cy="40" r="6.5" fill="#5a2a00"/>
          <circle cx="67" cy="40" r="6.5" fill="#5a2a00"/>
          <path d="M32 66h36" fill="none" stroke="#5a2a00" stroke-width="6" stroke-linecap="round"/>
        </svg>
      </div>
      <p class="survey__text"><strong>{{ survey.salutation }}</strong><br>erzählt uns von eurer ersten Saison!</p>
    </div>
    <div class="survey__scan">
      <img :src="imageUrl(survey.qrcode)" alt="" class="survey__code"/>
      <p class="survey__hint">Scannen und antworten</p>
    </div>
  </div>
</template>

<style scoped>
.survey {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 5cqw;
  box-sizing: border-box;
  height: 100%;
  padding: 3cqh 4cqw;
  border-radius: 1.6cqh;
  background: rgba(255, 255, 255, 0.95);
  box-shadow: 0 2px 12px rgba(15, 23, 42, 0.12);
}

.survey p {
  margin: 0;
}

.survey__call {
  display: flex;
  flex-direction: column;
  gap: 5cqh;
  min-width: 0;
}

.survey__faces {
  display: flex;
  gap: 2cqw;
}

.survey__face {
  width: min(23cqh, 13cqw);
  animation: survey-sway 2.4s ease-in-out infinite alternate;
}

/* Not in step, so they look alive. */
.survey__face:nth-child(2) {
  animation-delay: -0.8s;
}

.survey__face:nth-child(3) {
  animation-delay: -1.6s;
}

.survey--still .survey__face {
  animation: none;
}

@keyframes survey-sway {
  from {
    transform: rotate(-9deg);
  }
  to {
    transform: rotate(9deg) translateY(-1.5cqh);
  }
}

@media (prefers-reduced-motion: reduce) {
  .survey__face {
    animation: none;
  }
}

.survey__text {
  font-size: min(5.4cqh, 3.05cqw);
  line-height: 1.25;
}

.survey__scan {
  --code: min(52cqh, 34cqw);
  flex: none;
  width: var(--code);
  text-align: center;
}

.survey__code {
  display: block;
  width: var(--code);
  height: var(--code);
}

.survey__hint {
  font-size: min(3.6cqh, var(--code) * 0.075);
  font-weight: 700;
  line-height: 1.3;
}

@container (max-aspect-ratio: 1/1) {
  .survey {
    flex-direction: column;
    gap: 4cqh;
  }

  .survey__call {
    align-items: center;
    gap: 3cqh;
    text-align: center;
  }

  .survey__face {
    width: min(14cqh, 22cqw);
  }

  .survey__text {
    font-size: min(3.5cqh, 4.6cqw);
  }

  .survey__scan {
    --code: min(34cqh, 70cqw);
  }
}
</style>
