<script setup lang="ts">
import {computed, onMounted, onUnmounted, ref} from "vue";
import {useMultiPageTable} from "@/composables/useMultiPageTable";
import type {ResultTableData} from "@/models/resultTable";
import type {RobotGameSlideContent} from "@/models/robotGameSlideContent";
import type {FutureGameSlideContent} from "@/models/futureGameSlideContent";
import ResultTable from "./ResultTable.vue";

/** The result slides of all programs: they page through their tables and then hand over to the next slide. */
const props = defineProps<{
  tables: ResultTableData[],
  eventName?: string,
  content: RobotGameSlideContent | FutureGameSlideContent,
  preview: boolean,
  visible: boolean,
}>();

const emit = defineEmits<{ (e: 'next'): void }>();

const pages = computed(() => props.tables.flatMap((table) => {
  const size = table.onOnePage ? table.rows.length : Math.max(1, Math.floor(Number(props.content.teamsPerPage) || 8));
  const count = Math.ceil(table.rows.length / size) || 0;
  return Array.from({length: count}, (_, page) => ({...table, rows: table.rows.slice(page * size, (page + 1) * size)}));
}));

const isPaused = ref(false);
const {paginatedItems, handleArrow} = useMultiPageTable<ResultTableData>({
  items: pages,
  pageSize: ref(1),
  secondsPerPage: computed(() => props.content.secondsPerPage || 15),
  isActive: computed(() => props.visible && !props.preview),
  isPaused,
  onAutoEnd: () => emit('next'),
});
const page = computed(() => paginatedItems.value[0]);
const subtitle = computed(() => [page.value?.title, props.eventName].filter(Boolean).join(' · '));

function handleKeyDown(event: KeyboardEvent) {
  if (props.visible && !props.preview && event.key === 'Enter') {
    isPaused.value = !isPaused.value;
  }
}

onMounted(() => window.addEventListener('keydown', handleKeyDown));
onUnmounted(() => window.removeEventListener('keydown', handleKeyDown));

defineExpose({handleArrow, subtitle});
</script>

<template>
  <ResultTable :table="page" :colors="props.content"/>
</template>
