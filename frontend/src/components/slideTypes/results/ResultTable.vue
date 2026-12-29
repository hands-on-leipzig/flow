<script setup lang="ts">
import {computed, ref} from "vue";
import type {ResultTableData} from "@/models/resultTable";
import type {ResultTableColors} from "@/models/resultTableColors";
import {useScrollThenHold} from "../useScrollThenHold";

const props = defineProps<{
  /** Without a table there are no results yet. */
  table?: ResultTableData,
  colors: ResultTableColors & {highlightColor: string},
  /** Runs the scrolling and the display time. */
  active: boolean,
  paused: boolean,
}>();

/** The table was shown to its end for the display time of the slide. */
const emit = defineEmits<{ (e: 'done'): void }>();

const wrapperRef = ref<HTMLElement | null>(null);
const headRef = ref<HTMLElement | null>(null);
const viewportRef = ref<HTMLElement | null>(null);
const trackRef = ref<HTMLElement | null>(null);

// Widths in letters: the place, a value column and the least for the names.
const RANK_EM = 3.4;
const VALUE_EM = 4.2;
const TEAM_EM = 9;

/** Eight teams with one line each fill the height. */
const HEIGHT_EM = 17.1;
/** A table that is only a little too long gets smaller letters instead of scrolling. */
const LEAST_SHRINK = 0.8;

const style = computed(() => ({
  '--result-text': props.colors.textColor,
  '--result-background': props.colors.tableBackgroundColor,
  '--result-border': props.colors.tableBorderColor,
  '--result-highlight': props.colors.highlightColor,
}));

/** Sets the letter size and returns how far the table has to scroll. */
function fit() {
  const wrapper = wrapperRef.value;
  const head = headRef.value;
  const viewport = viewportRef.value;
  const track = trackRef.value;
  if (!wrapper?.clientHeight || !head || !viewport || !track) return {scrolls: [], emPx: 16};

  const widthEm = RANK_EM + TEAM_EM + VALUE_EM * (props.table?.columns.length ?? 0);
  const full = Math.min(wrapper.clientHeight / HEIGHT_EM, wrapper.clientWidth / widthEm);
  const setSize = (px: number) => wrapper.style.setProperty('--table-font-size', `${px}px`);
  const tooLong = () => Math.max(0, head.offsetHeight + track.offsetHeight - wrapper.clientHeight);

  for (let size = full; size >= full * LEAST_SHRINK; size -= full * 0.02) {
    setSize(size);
    if (tooLong() <= 1) return {scrolls: [], emPx: size};
  }
  setSize(full);
  return {scrolls: [{element: track, px: Math.max(0, track.offsetHeight - viewport.clientHeight)}], emPx: full};
}

useScrollThenHold({
  wrapper: wrapperRef,
  fit,
  active: () => props.active,
  paused: () => props.paused,
  // New points keep the scrolling going; other teams or columns change the height.
  shape: () => JSON.stringify([
    props.table?.title, props.table?.columns, props.table?.rows.map((row) => row.name).sort(),
  ]),
  onDone: () => emit('done'),
});
</script>

<template>
  <div ref="wrapperRef" class="result-table-wrapper" :style="style">
    <div v-if="!props.table" class="result-empty">
      <p>Hier erscheinen die Ergebnisse, sobald die erste Runde komplett ist.</p>
    </div>
    <div v-else class="result-table">
      <!-- The header stands still, so it is a table of its own with the same columns -->
      <div ref="headRef" class="result-table__head">
        <table>
          <colgroup>
            <col :style="{width: `${RANK_EM}em`}">
            <col>
            <col v-for="column in props.table.columns" :key="column" :style="{width: `${VALUE_EM}em`}">
          </colgroup>
          <thead>
          <tr>
            <th class="rank">Platz</th>
            <th class="team">Team</th>
            <th v-for="column in props.table.columns" :key="column" class="points">{{ column }}</th>
          </tr>
          </thead>
        </table>
      </div>
      <div ref="viewportRef" class="result-table__viewport">
        <div ref="trackRef" class="result-table__track">
          <table>
            <colgroup>
              <col :style="{width: `${RANK_EM}em`}">
              <col>
              <col v-for="column in props.table.columns" :key="column" :style="{width: `${VALUE_EM}em`}">
            </colgroup>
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
    </div>
  </div>
</template>

<style scoped src="./resultTable.css"></style>
