<script setup lang="ts">
import {computed, nextTick, ref, watch} from "vue";
import {useTableFontResize} from "@/composables/useTableFontResize";
import type {ResultTableData} from "@/models/resultTable";
import type {ResultTableColors} from "@/models/resultTableColors";

const props = defineProps<{
  /** Without a table there are no results yet. */
  table?: ResultTableData,
  colors: ResultTableColors & {highlightColor: string},
}>();

const wrapperRef = ref<HTMLElement | null>(null);
const tableRef = ref<HTMLTableElement | null>(null);

const {adjustFontSize} = useTableFontResize({
  wrapperRef,
  tableRef,
  minFont: 8,
  maxFont: 120,
});

watch(() => props.table, () => nextTick(adjustFontSize), {deep: true});

const colorVars = computed(() => ({
  '--result-text': props.colors.textColor,
  '--result-background': props.colors.tableBackgroundColor,
  '--result-border': props.colors.tableBorderColor,
  '--result-highlight': props.colors.highlightColor,
}));
</script>

<template>
  <div ref="wrapperRef" class="result-table-wrapper" :style="colorVars">
    <div v-if="!props.table" class="result-empty">
      <p>Hier erscheinen die Ergebnisse, sobald die erste Runde komplett ist.</p>
    </div>
    <div v-else ref="tableRef" class="result-table">
      <table>
        <thead>
        <tr>
          <th class="rank">Platz</th>
          <th class="team">Team</th>
          <th v-for="column in props.table.columns" :key="column" class="points">{{ column }}</th>
        </tr>
        </thead>
        <tbody>
        <tr v-for="row in props.table.rows" :key="row.id">
          <td class="rank">{{ row.rank }}</td>
          <td class="team">{{ row.name }}</td>
          <td v-for="(cell, index) in row.cells" :key="index" class="points" :class="{ best: cell.best }">
            <span>{{ cell.text }}</span>
          </td>
        </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>

<style scoped src="./resultTable.css"></style>
