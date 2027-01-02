<script setup lang="ts">
/** Grip to sort a list; the list needs handle=".drag-handle". */
import IconDraggable from '@/components/icons/IconDraggable.vue'
</script>

<template>
  <span class="drag-handle" title="Ziehen zum Sortieren" aria-hidden="true" @click.stop>
    <IconDraggable/>
  </span>
</template>

<style scoped>
.drag-handle {
  display: inline-flex;
  flex-shrink: 0;
  color: var(--color-text-muted);
  cursor: grab;
}

.drag-handle :deep(svg) {
  width: 1.15rem;
  height: 1.15rem;
}
</style>
