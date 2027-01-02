<script setup lang="ts">
import {computed, watch} from "vue";
import {emptyMapText, isPlace, splitFar, type TeamPlaces} from "./teamPlaces";
import {labelsCut} from "./labelsCut";
import MissingTeams from "./MissingTeams.vue";
import TeamsMap from "./TeamsMap.vue";
import TeamsMapLabels from "./TeamsMapLabels.vue";

/** All team names on one map. */
const props = defineProps<{places: TeamPlaces}>();

const split = computed(() => splitFar(props.places.towns.filter(isPlace), props.places.venue));
const focus = computed(() => [...split.value.near.map(({point}) => point), ...props.places.venue ? [props.places.venue] : []]);
watch(focus, (points) => { if (!points.length) labelsCut.value = false; });
</script>

<template>
  <div class="teams-signs">
    <TeamsMap :focus="focus" class="teams-signs__map">
      <template #empty>{{ emptyMapText(places) }}</template>
      <template #default="view">
        <TeamsMapLabels v-bind="view" :places="split.near" :far="split.far" :venue="places.venue"
                        @complete="labelsCut = !$event"/>
      </template>
    </TeamsMap>
    <MissingTeams :places="places"/>
  </div>
</template>

<style scoped>
.teams-signs {
  display: flex;
  flex-direction: column;
  height: 100%;
}

.teams-signs__map {
  flex: 1;
}
</style>
