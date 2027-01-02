<script setup lang="ts">
import {ref} from "vue";
import {TeamsMapSlideContent} from "../../../models/teamsMapSlideContent";
import {useTeamPlaces} from "./teamPlaces";
import TeamsMapSigns from "./TeamsMapSigns.vue";
import TeamsMapList from "./TeamsMapList.vue";
import TeamsMapTour from "./TeamsMapTour.vue";

const props = withDefaults(defineProps<{
  content: TeamsMapSlideContent,
  preview: boolean,
  eventId: number,
  visible?: boolean
}>(), {
  preview: false,
  visible: false
});

const emit = defineEmits<{ (e: 'next'): void }>();

const places = useTeamPlaces(props.eventId, () => props.content.programs, props.preview);

const tour = ref<InstanceType<typeof TeamsMapTour> | null>(null);
const handleArrow = (direction: 'left' | 'right') => tour.value?.handleArrow(direction) ?? false;
defineExpose({handleArrow});
</script>

<template>
  <div v-if="places" class="relative w-full h-full">
    <TeamsMapList v-if="content.view === 'list'" :places="places" :active="visible && !preview" @next="emit('next')"/>
    <TeamsMapTour v-else-if="content.view === 'tour'" ref="tour" :places="places" :active="visible && !preview" @next="emit('next')"/>
    <TeamsMapSigns v-else :places="places"/>
  </div>
</template>
