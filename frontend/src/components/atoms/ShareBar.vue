<script setup lang="ts">
/** Horizontal bar with its value behind it. `share` is a percentage, `label` defaults to it. */
defineProps<{share: number; label?: string}>()
</script>

<template>
  <div class="usage-bar">
    <span class="usage-bar__track" aria-hidden="true">
      <span class="usage-bar__fill" :style="{width: `${share}%`}"/>
    </span>
    <span class="usage-bar__label">{{ label ?? `${share} %` }}</span>
  </div>
</template>

<style scoped>
.usage-bar {
  display: flex;
  align-items: center;
  gap: 0.75rem;
}

.usage-bar__track {
  flex: 1;
  min-width: 4rem;
  height: 0.5rem;
  border-radius: 4px;
  background: var(--color-bg-muted);
  overflow: hidden;
}

.usage-bar__fill {
  display: block;
  height: 100%;
  border-radius: 0 4px 4px 0;
  background: #338ced;
}

.usage-bar__label {
  width: 3rem;
  text-align: right;
  font-variant-numeric: tabular-nums;
}
</style>
