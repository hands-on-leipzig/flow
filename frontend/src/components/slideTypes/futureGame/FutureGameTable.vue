<script setup lang="ts">
import {FutureGameSlideContent, type FutureGameRound, type FutureGameTeam} from "@/models/futureGameSlideContent";
import {computed, nextTick, ref, watch} from "vue";
import {useTableFontResize} from "@/composables/useTableFontResize";

const props = defineProps<{
  rounds: FutureGameRound[],
  teams: FutureGameTeam[],
  content: FutureGameSlideContent,
}>();

const wrapperRef = ref<HTMLElement | null>(null);
const tableRef = ref<HTMLTableElement | null>(null);

const hasResults = computed(() => props.rounds.length > 0 && props.teams.length > 0);

const {adjustFontSize} = useTableFontResize({
  wrapperRef,
  tableRef,
  minFont: 8,
  maxFont: 120,
});

watch(() => [props.teams, props.rounds], () => {
  nextTick(adjustFontSize);
}, {deep: true});

function formatAverage(value: number) {
  if (!Number.isFinite(value)) return '–';
  if (Number.isInteger(value)) return String(value);
  return value.toLocaleString('de-DE', {minimumFractionDigits: 1, maximumFractionDigits: 1});
}

const colors = computed(() => ({
  '--result-text': props.content.textColor,
  '--result-background': props.content.tableBackgroundColor,
  '--result-border': props.content.tableBorderColor,
}));
</script>

<template>
  <div ref="wrapperRef" class="result-table-wrapper" :style="colors">
    <div v-if="!hasResults" class="result-empty">Noch keine Ergebnisse</div>
    <div v-else ref="tableRef" class="result-table">
      <table>
        <thead>
        <tr>
          <th class="team">Team</th>
          <th v-for="round in rounds" :key="round.round" class="points">{{ round.label }}</th>
          <th class="points">Ø</th>
          <th class="rank">Platz</th>
        </tr>
        </thead>
        <tbody>
        <tr v-for="team in teams" :key="team.id">
          <td class="team">{{ team.name }}</td>
          <td v-for="(points, index) in team.points" :key="index" class="points">{{ points ?? '–' }}</td>
          <td class="points font-bold">{{ formatAverage(team.average) }}</td>
          <td class="rank">{{ team.rank }}</td>
        </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>

<style scoped src="../resultTable.css"></style>
