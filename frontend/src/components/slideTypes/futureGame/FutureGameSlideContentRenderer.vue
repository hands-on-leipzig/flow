<script setup lang="ts">
import {computed, onMounted, onUnmounted, ref} from "vue";
import axios from "axios";
import type {FutureGameSlideContent} from "@/models/futureGameSlideContent";
import {FUTURE_GAME_EXAMPLE, futureGameTables, type FutureGameResponse} from "@/models/resultTable";
import ResultSlide from "../results/ResultSlide.vue";
import {useFutureGameTestResults} from "../results/testResults";

const props = withDefaults(defineProps<{
  content: FutureGameSlideContent,
  preview: boolean,
  eventId: number,
  visible?: boolean
}>(), {
  visible: false
});

const emit = defineEmits<{ (e: 'next'): void }>();

const REFRESH_MS = 60 * 1000;

const game = ref<FutureGameResponse | null>(null);
const testResults = useFutureGameTestResults(props.eventId, () => game.value?.rounds);
const tables = computed(() => {
  if (testResults.value) return futureGameTables(testResults.value());
  const results = futureGameTables(game.value);
  return results.length || !props.preview ? results : futureGameTables(FUTURE_GAME_EXAMPLE);
});

async function loadGame() {
  try {
    game.value = (await axios.get(`/scor/public/game/${props.eventId}`)).data;
  } catch (error: any) {
    // The last results stay; the next try follows with the refresh.
    console.error(error?.message || error);
  }
}

let refreshTimer: number | undefined;
onMounted(() => {
  loadGame();
  if (!props.preview) refreshTimer = window.setInterval(loadGame, REFRESH_MS);
});
onUnmounted(() => clearInterval(refreshTimer));

const slide = ref<InstanceType<typeof ResultSlide> | null>(null);
defineExpose({
  handleArrow: (direction: 'left' | 'right') => slide.value?.handleArrow(direction) ?? false,
  subtitle: computed(() => slide.value?.subtitle),
});
</script>

<template>
  <ResultSlide ref="slide" :tables="tables" :content="props.content"
               :preview="props.preview" :visible="props.visible" @next="emit('next')"/>
</template>
