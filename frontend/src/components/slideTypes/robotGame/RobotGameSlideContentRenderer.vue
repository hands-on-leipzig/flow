<script setup lang="ts">
import {computed, onMounted, onUnmounted, ref} from "vue";
import type {RobotGameSlideContent} from "@/models/robotGameSlideContent";
import {ROBOT_GAME_EXAMPLE, robotGameTables} from "@/models/resultTable";
import {useScores} from "@/services/useScores";
import ResultSlide from "../results/ResultSlide.vue";
import {useRobotGameTestResults} from "../results/testResults";

const props = withDefaults(defineProps<{
  content: RobotGameSlideContent,
  preview: boolean,
  eventId: number,
  visible?: boolean
}>(), {
  visible: false
});

const emit = defineEmits<{ (e: 'next'): void }>();

const {scores, loadScores, startAutoRefresh, stopAutoRefresh} = useScores(props.eventId);
const testResults = useRobotGameTestResults(props.eventId);
const tables = computed(() => {
  if (testResults.value) return robotGameTables(testResults.value);
  const results = robotGameTables(scores.value);
  return results.length || !props.preview ? results : robotGameTables(ROBOT_GAME_EXAMPLE);
});

onMounted(() => {
  loadScores();
  if (!props.preview) startAutoRefresh();
});
onUnmounted(stopAutoRefresh);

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
