<script setup lang="ts">
defineProps<{
  on: boolean
  /** Teams with a score in the round, shown as "3 von 5". */
  progress?: { done: number, total: number } | null
  busy?: boolean
  disabled?: boolean
  compact?: boolean
}>()

const emit = defineEmits<{ toggle: [] }>()
</script>

<template>
  <button
      type="button"
      :disabled="disabled"
      :aria-pressed="on"
      :class="['round-toggle', on ? 'round-toggle--on' : 'glass-btn-secondary', busy ? 'opacity-70' : '', compact ? 'round-toggle--compact' : '']"
      @click="emit('toggle')"
  >
    <slot/>
    <span
        v-if="progress"
        class="round-toggle__progress"
        :class="{'round-toggle__progress--complete': !on && progress.total > 0 && progress.done >= progress.total}"
    >{{ progress.done }} von {{ progress.total }}</span>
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

/* All teams scored, but not released yet. */
.round-toggle__progress--complete {
  font-weight: 700;
  opacity: 1;
  color: color-mix(in srgb, #16a34a 70%, var(--color-text));
}

.round-toggle__progress--complete::before {
  content: '✓ ';
}

.round-toggle--compact {
  min-height: 2rem;
  min-width: 0;
  padding: 0.3rem 0.4rem;
  font-size: 0.8125rem;
}

.round-toggle--on {
  border: 1px solid color-mix(in srgb, #16a34a 45%, transparent);
  color: color-mix(in srgb, #16a34a 70%, var(--color-text));
  background: color-mix(in srgb, #16a34a 16%, transparent);
}
</style>
