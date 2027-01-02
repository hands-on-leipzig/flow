<script setup lang="ts">
import {computed} from 'vue'
import {volunteerDisplayName, type VolunteerPersonRef} from '@/utils/volunteerPerson'

const props = defineProps<{
  person: Pick<VolunteerPersonRef, 'first_name' | 'last_name'>
  cancelled: boolean
  disabled?: boolean
}>()

const emit = defineEmits<{toggle: []}>()

const label = computed(() => {
  const name = volunteerDisplayName(props.person)
  return props.cancelled ? `Zurücknehmen: Absage von ${name}` : `Absagen: ${name} kommt nicht zu dieser Veranstaltung`
})
</script>

<template>
  <button
      type="button"
      class="vol-cancel-btn"
      :disabled="disabled"
      :aria-label="label"
      :title="label"
      @click="emit('toggle')"
  >{{ cancelled ? 'Zurücknehmen' : 'Absagen' }}</button>
</template>

<style scoped>
.vol-cancel-btn {
  padding: 0.05rem 0.5rem;
  border: 1px solid color-mix(in srgb, var(--color-text-subtle) 45%, transparent);
  border-radius: 999px;
  background: transparent;
  color: var(--color-text-muted);
  font-size: 0.7rem;
  white-space: nowrap;
  cursor: pointer;
}

.vol-cancel-btn:hover {
  border-color: var(--color-text-subtle);
  color: var(--color-text);
}
</style>
