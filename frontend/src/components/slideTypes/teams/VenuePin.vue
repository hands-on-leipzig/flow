<script setup lang="ts">
import type {Xy} from "./labelLayout";

defineProps<{at: Xy}>();
</script>

<template>
  <svg class="venue-pin" :style="{ left: `${at.x}px`, top: `${at.y}px` }" viewBox="0 0 24 36" aria-hidden="true">
    <path d="M12 0C5.4 0 0 5.4 0 12c0 9 12 24 12 24s12-15 12-24C24 5.4 18.6 0 12 0z" fill="#111"/>
    <circle cx="12" cy="11" r="4.5" fill="#fff"/>
  </svg>
</template>

<style scoped>
.venue-pin {
  position: absolute;
  width: 3.4cqh;
  height: 5.1cqh;
  transform: translate(-50%, -100%);
  filter: drop-shadow(0 1px 2px rgba(0, 0, 0, 0.45));
}
</style>
