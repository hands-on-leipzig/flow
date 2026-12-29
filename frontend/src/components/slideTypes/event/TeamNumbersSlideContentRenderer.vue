<script setup lang="ts">
import {computed} from "vue";
import axios from "axios";
import type {EventSlideContent} from "@/models/eventSlideContent";
import ProgramOfficialName from "@/components/atoms/ProgramOfficialName.vue";
import {programId, programOfficialHtml} from "@/utils/eventPrograms";
import {programLogoAlt, programLogoSrc} from "@/utils/images";
import {qualificationText} from "@/utils/qualification";
import {loadEventPrograms, loadTeamLanes, programForLane, selectedLanes} from "../teams/teamLanes";
import {useRefreshed} from "./useRefreshed";

const props = defineProps<{
  content: EventSlideContent,
  preview: boolean,
  eventId: number,
}>();

const lanes = useRefreshed(async () => {
  const [rows, programs] = await Promise.all([loadTeamLanes(props.eventId), loadEventPrograms(props.eventId)]);
  return rows.map((lane) => ({...lane, program: programForLane(lane, programs)}));
}, props.preview);

// Loaded on its own: it comes from another system, and the numbers do not have to wait for it.
const qualification = useRefreshed(async () => {
  const {data} = await axios.get(`/publish/public-information/${props.eventId}`);
  // Without any teams that system did not answer, so the last places stay.
  if (!data?.teams?.lanes?.length && qualification.value) return qualification.value;
  return Array.isArray(data?.qualification) ? data.qualification : [];
}, props.preview);

const cards = computed(() => selectedLanes(lanes.value ?? [], props.content.programs)
    .filter((lane) => lane.teams?.length)
    .map((lane) => ({
      program: lane.program,
      color: lane.program.color_hex ? `#${String(lane.program.color_hex).replace(/^#/, '')}` : '#334155',
      count: lane.teams!.length,
      places: qualificationText(qualification.value?.find((row) => Number(row.program_id) === Number(lane.program_id))),
    })));

const hasPlaces = computed(() => cards.value.some((card) => card.places));
</script>

<template>
  <div class="numbers" :style="{ '--count': Math.max(1, cards.length) }">
    <p v-if="lanes && !cards.length" class="numbers__empty">Keine Teams vorhanden</p>
    <article v-for="card in cards" :key="programId(card.program)" class="numbers__card" :style="{ '--color': card.color }">
      <img :src="programLogoSrc(card.program)" :alt="programLogoAlt(card.program)" class="numbers__logo"/>
      <h2 class="numbers__program"><ProgramOfficialName :html="programOfficialHtml(card.program)"/></h2>
      <p class="numbers__count"><strong>{{ card.count }}</strong> {{ card.count === 1 ? 'Team' : 'Teams' }}</p>
      <p v-if="hasPlaces" class="numbers__places">{{ card.places }}</p>
    </article>
  </div>
</template>

<style scoped>
/* Sizes follow the width of a card, so three programs fit as well as one. */
.numbers {
  --unit: min(1cqh, 94cqw / var(--count) / 48);
  display: flex;
  align-items: stretch;
  justify-content: center;
  gap: 2cqw;
  height: 100%;
}

.numbers__card {
  display: flex;
  flex: 1 1 0;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: calc(2.2 * var(--unit));
  box-sizing: border-box;
  min-width: 0;
  max-width: 60cqw;
  padding: calc(2 * var(--unit));
  border-top: 1cqh solid var(--color);
  border-radius: 1.6cqh;
  background: rgba(255, 255, 255, 0.95);
  box-shadow: 0 2px 12px rgba(15, 23, 42, 0.12);
  text-align: center;
  text-wrap: balance;
}

.numbers__card > * {
  max-width: 100%;
  margin: 0;
}

.numbers__logo {
  height: calc(14 * var(--unit));
  object-fit: contain;
}

.numbers__program {
  font-size: calc(3.6 * var(--unit));
  display: flex;
  align-items: center;
  /* Always two lines, so the numbers of all programs stand side by side. */
  min-height: 2.4em;
  font-weight: 400;
  line-height: 1.2;
}

.numbers__count {
  font-size: calc(5 * var(--unit));
  font-weight: 700;
  line-height: 1;
}

.numbers__count strong {
  display: block;
  font-size: calc(18 * var(--unit));
  line-height: 1;
}

.numbers__places {
  font-size: calc(3.4 * var(--unit));
  min-height: 3.75em;
  font-weight: 700;
  line-height: 1.25;
  color: #334155;
  overflow-wrap: anywhere;
}

.numbers__empty {
  align-self: center;
  margin: 0;
  padding: 3cqh 4cqw;
  border-radius: 1.6cqh;
  background: rgba(255, 255, 255, 0.95);
  font-size: 4cqh;
  font-weight: 700;
  color: #475569;
}
</style>
