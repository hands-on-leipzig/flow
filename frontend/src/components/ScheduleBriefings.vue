<script setup lang="ts">
import { computed, onActivated, onMounted, watch } from 'vue'
import { clockTime, minutesOfDay, useBriefingDialog } from '@/composables/useBriefingDialog'
import { useScheduleWorkspace } from '@/composables/useScheduleWorkspace'
import { exploreGroupLabel, exploreGroupStyle, hasTwoExploreGroups } from '@/utils/exploreGroups'

defineOptions({ name: 'ScheduleBriefings' })

const { selectedPlanId, previewReload, parameters } = useScheduleWorkspace()
const { openings, openCode, errorMessage, loading, loadOpenings } = useBriefingDialog()

const twoGroups = computed(() => hasTwoExploreGroups(parameters.value))

function reload() {
  void loadOpenings(selectedPlanId.value)
}

onMounted(reload)
onActivated(reload)
// Start times move after a generator run.
watch(() => [selectedPlanId.value, previewReload.value], reload)
</script>

<template>
  <div class="flex flex-col gap-3 pb-2">
    <p v-if="errorMessage" class="glass-alert-warning">{{ errorMessage }}</p>
    <p v-else-if="!loading && openings.length === 0" class="text-sm text-[var(--color-text-muted)]">
      Es gibt noch keine Eröffnung in diesem Zeitplan.
    </p>

    <section
        v-for="opening in openings"
        :key="opening.code"
        class="opening-card"
        :class="{
          'opening-card--open': openCode === opening.code,
          'opening-card--explore-group': exploreGroupStyle(opening.code, twoGroups),
        }"
        :style="exploreGroupStyle(opening.code, twoGroups)"
    >
      <div class="min-w-0">
        <h3 class="m-0 text-base font-semibold text-[var(--color-text)]">{{ exploreGroupLabel(opening.label, opening.code, twoGroups) }}</h3>
        <p class="m-0 text-sm text-[var(--color-text-muted)] tabular-nums">
          {{ clockTime(minutesOfDay(opening.start)) }} Uhr · {{ opening.duration_min }} Min
        </p>
      </div>
      <button type="button" class="glass-btn-secondary" @click="openCode = opening.code">
        <i class="bi bi-sliders" aria-hidden="true"/>
        <span>Zugehörige Briefings anpassen</span>
      </button>
    </section>
  </div>
</template>

<style scoped>
.opening-card {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  padding: 0.75rem 1rem;
  border: 1px solid var(--color-border);
  border-radius: var(--radius);
}

.opening-card--open {
  border-color: var(--color-accent);
  box-shadow: inset 0 0 0 1px var(--color-accent);
}

/* After --open, so that the open card keeps its group color on the left. */
.opening-card--explore-group {
  border-left: 4px solid var(--explore-group-color);
}
</style>
