<script setup lang="ts">
defineProps<{
  on: boolean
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
  </button>
</template>

<style scoped>
.round-toggle {
  min-height: 3rem;
  border-radius: var(--radius);
  padding: 0.75rem 1rem;
  font-size: 0.875rem;
  font-weight: 600;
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
