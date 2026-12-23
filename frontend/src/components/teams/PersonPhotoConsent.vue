<script setup lang="ts">
import {computed} from 'vue'
import {PHOTO_CONSENT_OPTIONS, photoConsentSourceLabel, type PhotoConsent} from '@/utils/teamPlayers'

/** Fotoerlaubnis of one person: Offen / Liegt vor / Nicht erteilt. Saving is up to the parent. */
const props = defineProps<{
  consent?: PhotoConsent | null
  /** Person label for screen readers. */
  label: string
  disabled?: boolean
  /** Shown as tooltip when disabled, e.g. for rows that are not saved yet. */
  disabledHint?: string
}>()

const emit = defineEmits<{
  change: [status: 'granted' | 'denied' | null]
}>()

const value = computed(() => props.consent?.status ?? '')
const title = computed(() => (props.disabled && props.disabledHint) ? props.disabledHint : photoConsentSourceLabel(props.consent))

function onChange(raw: string) {
  emit('change', raw === 'granted' || raw === 'denied' ? raw : null)
}
</script>

<template>
  <span class="person-photo-consent" :title="title">
    <select
        class="select-input team-data-control"
        :class="{
          'person-photo-consent--open': !consent,
          'person-photo-consent--denied': consent?.status === 'denied',
        }"
        :aria-label="`Fotoerlaubnis ${label}`"
        :value="value"
        :disabled="disabled"
        @change="onChange(($event.target as HTMLSelectElement).value)"
    >
      <option v-for="option in PHOTO_CONSENT_OPTIONS" :key="option.value" :value="option.value">
        {{ option.label }}
      </option>
    </select>
    <i v-if="consent?.has_document" class="bi bi-file-earmark-check" aria-hidden="true"/>
  </span>
</template>

<style scoped>
.person-photo-consent {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
}

.person-photo-consent--open {
  color: var(--color-text-muted, #64748b);
}

.person-photo-consent--denied {
  color: var(--color-danger, #b91c1c);
}
</style>
