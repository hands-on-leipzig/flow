<script setup lang="ts">
import type {TeamPlaces} from "./teamPlaces";
import {computed} from "vue";

/** Teams that are not on the map, because they have no town or nobody knows it, or not yet. */
const props = defineProps<{places: TeamPlaces}>();

const teamsOf = (searching: boolean) => props.places.towns
    .filter((town) => !town.point && town.searching === searching)
    .flatMap((town) => town.teams.map((team) => `${team.name} (${town.name})`));

const names = computed(() => [...teamsOf(false), ...props.places.homeless.map((team) => team.name)]);
const waiting = computed(() => props.places.waiting ? teamsOf(true) : []);
</script>

<template>
  <p v-if="names.length || waiting.length" class="missing-teams">
    <template v-if="names.length"><strong>Nicht auf der Karte:</strong> {{ names.join(' · ') }} </template>
    <template v-if="waiting.length"><strong>Ort wird noch gesucht:</strong> {{ waiting.join(' · ') }}</template>
  </p>
</template>

<style scoped>
.missing-teams {
  flex-shrink: 0;
  box-sizing: border-box;
  margin: 1cqh 0 0;
  padding: 0.6cqh 1.4cqh;
  border-radius: 1cqh;
  background: rgba(255, 255, 255, 0.95);
  color: #0f172a;
  font-size: 2.3cqh;
  line-height: 1.35;
}
</style>
