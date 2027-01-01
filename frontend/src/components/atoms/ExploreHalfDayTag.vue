<script setup lang="ts">
/** „Vormittag“ / „Nachmittag“ with the stripe in the color of the Explore group; nothing with one group. */
import {computed} from 'vue'
import {exploreHalfDayColor, exploreHalfDayLabel, type ExploreHalfDay} from '@/utils/exploreGroups'

defineOptions({name: 'ExploreHalfDayTag'})

const props = defineProps<{group: ExploreHalfDay}>()

const label = computed(() => exploreHalfDayLabel(props.group))
const color = computed(() => exploreHalfDayColor(props.group))
</script>

<template>
  <span v-if="label" class="half-day">
    <span v-if="color" class="half-day__stripe" :style="{background: color}" aria-hidden="true"/>
    {{ label }}
  </span>
</template>

<style scoped>
.half-day {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  white-space: nowrap;
}

.half-day__stripe {
  width: 0.25rem;
  height: 1em;
  border-radius: 2px;
  flex-shrink: 0;
}
</style>
