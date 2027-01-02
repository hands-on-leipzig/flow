<script setup lang="ts">
import {formatDateTime} from '@/utils/dateTimeFormat'

defineProps<{cancelledAt?: string | null}>()
</script>

<template>
  <span
      v-if="cancelledAt"
      class="vol-cancelled-badge"
      :title="`Abgesagt am ${formatDateTime(cancelledAt, true)}`"
  >Abgesagt</span>
</template>

<style scoped>
.vol-cancelled-badge {
  padding: 0.05rem 0.4rem;
  border-radius: 999px;
  background: color-mix(in srgb, var(--color-danger, #dc2626) 14%, transparent);
  color: var(--color-danger, #b91c1c);
  font-size: 0.65rem;
  font-weight: 650;
  white-space: nowrap;
}
</style>
