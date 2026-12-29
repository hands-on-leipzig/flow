<script setup lang="ts">
import {computed, onMounted, onUnmounted, ref, watch} from "vue";
import type {ResultTableData} from "@/models/resultTable";
import type {RobotGameSlideContent} from "@/models/robotGameSlideContent";
import type {FutureGameSlideContent} from "@/models/futureGameSlideContent";
import {slidesPaused} from "../slidePause";
import ResultTable from "./ResultTable.vue";

/** The result slides of all programs: they show their tables one after the other and then hand over to the next slide. */
const props = defineProps<{
  tables: ResultTableData[],
  content: RobotGameSlideContent | FutureGameSlideContent,
  preview: boolean,
  visible: boolean,
}>();

const emit = defineEmits<{ (e: 'next'): void }>();

const active = computed(() => props.visible && !props.preview);
const position = ref(0);
/** Counts up to start a table from the top. */
const run = ref(0);
const index = computed(() => Math.min(position.value, Math.max(0, props.tables.length - 1)));
const table = computed<ResultTableData | undefined>(() => props.tables[index.value]);
const subtitle = computed(() => table.value?.title);

function show(target: number) {
  position.value = target;
  run.value++;
}

function onDone() {
  if (index.value + 1 < props.tables.length) {
    show(index.value + 1);
    return;
  }
  emit('next');
  // Still shown if it is the only slide.
  show(0);
}

watch(active, () => show(0));

function handleArrow(direction: 'left' | 'right'): boolean {
  const target = index.value + (direction === 'right' ? 1 : -1);
  if (target < 0 || target >= props.tables.length) return false;
  show(target);
  return true;
}

const heldByKey = ref(false);

function handleKeyDown(event: KeyboardEvent) {
  if (active.value && event.key === 'Enter') {
    heldByKey.value = !heldByKey.value;
  }
}

onMounted(() => window.addEventListener('keydown', handleKeyDown));
onUnmounted(() => window.removeEventListener('keydown', handleKeyDown));

defineExpose({handleArrow, subtitle});
</script>

<template>
  <ResultTable :key="run" :table="table" :colors="props.content" :active="active"
               :paused="heldByKey || slidesPaused" @done="onDone"/>
</template>
