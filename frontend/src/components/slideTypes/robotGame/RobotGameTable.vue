<script setup lang="ts">
import type {Team} from "@/models/robotGameScores";
import {getDemoData} from '@/services/useScores';
import {RobotGameSlideContent} from "@/models/robotGameSlideContent";
import {computed, nextTick, ref, watch} from "vue";
import {useTableFontResize} from "@/composables/useTableFontResize";

const props = defineProps<{
  round?: string,
  paginatedTeams?: Team[],
  content: RobotGameSlideContent,
  demo?: boolean
}>();

const wrapperRef = ref<HTMLElement | null>(null);
const tableRef = ref<HTMLTableElement | null>(null);

const teams = computed(() => {
  if (props.paginatedTeams) {
    return props.paginatedTeams;
  } else if (props.demo) {
    const demo = getDemoData();
    return demo.slice(0, props.content.teamsPerPage);
  }
});

const {adjustFontSize} = useTableFontResize({
  wrapperRef,
  tableRef,
  minFont: 8,
  maxFont: 120,
});

watch(() => [props.paginatedTeams], () => {
  nextTick(adjustFontSize);
}, {deep: true});

const colors = computed(() => ({
  '--result-text': props.content.textColor,
  '--result-background': props.content.tableBackgroundColor,
  '--result-border': props.content.tableBorderColor,
  '--result-highlight': props.content.highlightColor,
}));
</script>

<template>
  <div ref="wrapperRef" class="result-table-wrapper" :style="colors">
    <div v-if="!round" class="result-empty">Noch keine Ergebnisse</div>
    <div v-else ref="tableRef" class="result-table">
      <table>
        <thead>
        <tr>
          <th class="team">Team</th>
          <template v-if="round === 'VR'">
            <th class="points">R I</th>
            <th class="points">R II</th>
            <th class="points">R III</th>
          </template>
          <th v-else class="points">Punkte</th>
          <th class="rank">Platz</th>
        </tr>
        </thead>
        <tbody>
        <tr v-for="team in teams" :key="team.id">
          <td class="team">{{ team.name }}</td>
          <td v-for="(score, index) in team.scores" :key="index" class="points" :class="{ best: score.highlight }">
            <span>{{ score.points }}</span>
          </td>
          <td class="rank">{{ team.rank }}</td>
        </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>

<style scoped src="../resultTable.css"></style>
