<script setup lang="ts">
import {seasonLogoSrc} from '@/utils/images'

/** Season picker, shared by the event dialog and the admin pages. */
defineProps<{
  seasons: {id: number; name: string}[]
  currentSeasonId: number | null
  disabled?: boolean
}>()

const selectedId = defineModel<number | null>({required: true})
</script>

<template>
  <div class="season-chips" role="tablist" aria-label="Saison">
    <button
        v-for="season in seasons"
        :key="season.id"
        type="button"
        role="tab"
        class="season-chip"
        :class="{'is-active': selectedId === season.id}"
        :aria-selected="selectedId === season.id"
        :disabled="disabled"
        @click="selectedId = season.id"
    >
      <img :src="seasonLogoSrc(season.name)" alt="" class="season-chip-logo">
      <span>{{ season.name }}</span>
      <span v-if="season.id === currentSeasonId" class="season-chip-badge">aktuell</span>
    </button>
  </div>
</template>

<style scoped>
.season-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
}

.season-chip {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  padding: 0.35rem 0.65rem 0.35rem 0.4rem;
  border-radius: 999px;
  border: 1px solid color-mix(in srgb, var(--color-border-strong) 40%, transparent);
  background: #fff;
  color: var(--color-text-muted);
  font-size: 0.78rem;
  font-weight: 650;
  cursor: pointer;
  transition: border-color 0.12s ease, background 0.12s ease, color 0.12s ease, box-shadow 0.12s ease;
}

.season-chip:disabled {
  cursor: not-allowed;
  opacity: 0.6;
}

.season-chip:hover:not(:disabled) {
  color: var(--color-text);
  border-color: color-mix(in srgb, var(--color-border-strong) 60%, transparent);
}

.season-chip.is-active {
  color: #9a3412;
  background: color-mix(in srgb, var(--color-accent) 14%, #fff);
  border-color: color-mix(in srgb, var(--color-accent) 45%, transparent);
  box-shadow: 0 0 0 1px color-mix(in srgb, var(--color-accent) 20%, transparent);
}

.season-chip-logo {
  width: 1.25rem;
  height: 1.25rem;
  object-fit: contain;
}

.season-chip-badge {
  font-size: 0.62rem;
  font-weight: 700;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  padding: 0.1rem 0.35rem;
  border-radius: 999px;
  background: color-mix(in srgb, var(--color-accent) 18%, transparent);
  color: #9a3412;
}

/* Opaque, because the event dialog is white in dark mode as well. */
:global([data-theme='dark'] .season-chip) {
  background: #292524;
}

:global([data-theme='dark'] .season-chip.is-active) {
  color: var(--color-text);
  background: color-mix(in srgb, var(--color-accent) 30%, #292524);
}

:global([data-theme='dark'] .season-chip-badge) {
  color: var(--color-text);
}
</style>
