<script setup lang="ts">
import {computed} from 'vue'

/**
 * Locked until every team has its score, then selectable with a green border, all green once public.
 * A public round can always be taken back. Without scores ("– von 5") the round stays selectable.
 */
const props = defineProps<{
  on: boolean
  /** Teams with a score in the round, shown as "3 von 5". Scores unknown: null. */
  progress?: { done: number | null, total: number } | null
  /** Green border without progress, e.g. once every stage slot has a team. Never locks. */
  ready?: boolean
  /** Second line in place of the progress. */
  note?: string
  busy?: boolean
  disabled?: boolean
  compact?: boolean
}>()

const emit = defineEmits<{ toggle: [] }>()

const known = computed(() => props.progress && props.progress.done !== null)
const complete = computed(() => !!props.progress && props.progress.done !== null && props.progress.done >= props.progress.total)
const locked = computed(() => !props.on && !!known.value && !complete.value)
</script>

<template>
  <button
      type="button"
      :disabled="disabled || locked"
      :aria-pressed="on"
      :class="['round-toggle', on ? 'round-toggle--on' : 'glass-btn-secondary', !on && (complete || ready) ? 'round-toggle--ready' : '', busy ? 'opacity-70' : '', compact ? 'round-toggle--compact' : '']"
      @click="emit('toggle')"
  >
    <slot/>
    <span v-if="progress" class="round-toggle__progress">{{ progress.done ?? '–' }} von {{ progress.total }}</span>
    <span v-else-if="note" class="round-toggle__progress">{{ note }}</span>
  </button>
</template>

<style scoped>
.round-toggle {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 0;
  min-height: 3rem;
  border-radius: var(--radius);
  padding: 0.75rem 1rem;
  font-size: 0.875rem;
  font-weight: 600;
}

.round-toggle__progress {
  white-space: nowrap;
  font-size: 0.75rem;
  font-weight: 500;
  opacity: 0.75;
}

.round-toggle--compact {
  min-height: 2rem;
  min-width: 0;
  padding: 0.3rem 0.4rem;
  font-size: 0.8125rem;
}

.round-toggle--ready {
  border: 2px solid #16a34a;
}

.round-toggle--on {
  border: 1px solid color-mix(in srgb, #16a34a 45%, transparent);
  color: color-mix(in srgb, #16a34a 70%, var(--color-text));
  background: color-mix(in srgb, #16a34a 16%, transparent);
}
</style>
