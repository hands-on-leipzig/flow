<script setup lang="ts">
/** Chooses slides that lose a setting of their own and follow the slideshow again. */
import {ref} from 'vue'

const props = defineProps<{
  title: string
  slides: {id: number, name: string, detail: string}[]
}>()

const emit = defineEmits<{
  (e: 'apply', ids: number[]): void
  (e: 'close'): void
}>()

const allIds = () => props.slides.map(({id}) => id)
const chosen = ref<number[]>(allIds())
</script>

<template>
  <div class="glass-scrim fixed inset-0 flex items-center justify-center z-[100] p-4" @click="emit('close')">
    <div class="glass-modal w-full !max-w-lg" role="dialog" aria-modal="true" @click.stop>
      <div class="glass-modal-header flex items-center justify-between gap-3">
        <h3 class="text-lg font-semibold">{{ title }}</h3>
        <button type="button" class="text-2xl leading-none opacity-80 hover:opacity-100" title="Schließen"
                @click="emit('close')">&times;
        </button>
      </div>
      <p class="text-sm text-[var(--color-text-muted)] mb-3">
        <slot/>
      </p>
      <div class="slide-selection">
        <label v-for="slide in slides" :key="slide.id" class="slide-selection__row">
          <input v-model="chosen" type="checkbox" :value="slide.id"/>
          <span class="slide-selection__name">{{ slide.name || 'Unbenannte Folie' }}</span>
          <span class="slide-selection__detail">{{ slide.detail }}</span>
        </label>
      </div>
      <div class="glass-modal-footer flex items-center justify-between gap-3">
        <button type="button" class="text-sm font-medium whitespace-nowrap text-[var(--color-accent)]"
                @click="chosen = chosen.length ? [] : allIds()">
          {{ chosen.length ? 'Keine auswählen' : 'Alle auswählen' }}
        </button>
        <div class="flex gap-2">
          <button type="button" class="glass-btn-secondary slide-selection__btn" @click="emit('close')">
            Abbrechen
          </button>
          <button type="button" class="glass-btn-accent slide-selection__btn" :disabled="!chosen.length"
                  @click="emit('apply', chosen)">
            Übernehmen ({{ chosen.length }})
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.slide-selection {
  display: flex;
  flex-direction: column;
  gap: 2px;
  max-height: 50vh;
  overflow-y: auto;
  padding: 0.3rem;
  border-radius: 10px;
  border: 1px solid var(--color-border-strong);
  background: var(--color-bg-elevated);
}

.slide-selection__row {
  display: flex;
  align-items: center;
  gap: 0.6rem;
  padding: 0.45rem 0.5rem;
  border-radius: 7px;
  font-size: 0.875rem;
  cursor: pointer;
}

.slide-selection__row:hover {
  background: var(--color-bg-hover);
}

.slide-selection__row input {
  accent-color: var(--color-accent);
}

.slide-selection__name {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.slide-selection__detail {
  font-size: 0.75rem;
  font-variant-numeric: tabular-nums;
  text-align: right;
  color: var(--color-text-muted);
}

.slide-selection__btn {
  padding: 0.55rem 1rem;
  font-size: 0.875rem;
  white-space: nowrap;
}
</style>
