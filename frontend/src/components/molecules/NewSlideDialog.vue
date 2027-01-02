<script setup lang="ts">
/** "Neue Folie": all templates at a glance, and the copied slide if there is one. */
import {computed, onMounted, onUnmounted, ref} from 'vue'
import Spinner from '@/components/atoms/Spinner.vue'
import SlideTemplateSketch from '@/components/molecules/SlideTemplateSketch.vue'
import {SLIDE_TEMPLATES} from '@/constants/slideTemplates'
import {useAdminInlineVisibility} from '@/composables/useAdminInlineVisibility'

const props = defineProps<{
  /** Ids of the programs of the event. */
  programs: number[]
  /** Name of the copied slide, or null if none is copied. */
  copied: string | null
  /** Name of the slideshow it comes from, or null if that is the open one. */
  copiedFrom: string | null
  /** Type of the slide that is being created, or "copy". */
  busy: string | null
}>()

const emit = defineEmits<{
  (e: 'pick', type: string): void
  (e: 'paste'): void
  (e: 'close'): void
}>()

const {showAdminInline} = useAdminInlineVisibility()
const showAll = ref(false)

const fitting = computed(() => SLIDE_TEMPLATES.filter(({program}) => !program || props.programs.includes(program)))
const templates = computed(() => showAll.value && showAdminInline.value ? SLIDE_TEMPLATES : fitting.value)

function close() {
  if (!props.busy) emit('close')
}

function onKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape') close()
}

onMounted(() => window.addEventListener('keydown', onKeydown))
onUnmounted(() => window.removeEventListener('keydown', onKeydown))
</script>

<template>
  <div class="glass-scrim fixed inset-0 flex items-center justify-center z-[100] p-4" @click="close">
    <div class="glass-modal new-slide" role="dialog" aria-modal="true" aria-labelledby="new-slide-title" @click.stop>
      <div class="glass-modal-header flex items-center justify-between gap-3">
        <h3 id="new-slide-title" class="text-lg font-semibold">Neue Folie</h3>
        <button type="button" class="text-2xl leading-none opacity-80 hover:opacity-100" title="Schließen" @click="close">&times;</button>
      </div>

      <div class="new-slide__body">
        <button v-if="copied !== null" type="button" class="new-slide__paste" :disabled="!!busy" @click="emit('paste')">
          <Spinner v-if="busy === 'copy'" size="sm"/>
          <i v-else class="bi bi-clipboard-check" aria-hidden="true"/>
          <strong>Einfügen</strong>
          <span>{{ copied || 'Unbenannte Folie' }}<template v-if="copiedFrom"> aus „{{ copiedFrom }}“</template></span>
        </button>

        <div class="new-slide__grid">
          <button
              v-for="template in templates"
              :key="template.type"
              type="button"
              class="new-slide__template"
              :disabled="!!busy"
              @click="emit('pick', template.type)"
          >
            <component :is="template.iconComponent" v-if="template.iconComponent" class="new-slide__icon"/>
            <i v-else class="bi new-slide__icon" :class="template.icon" aria-hidden="true"/>
            <span class="new-slide__sketch">
              <SlideTemplateSketch :type="template.type"/>
              <span v-if="busy === template.type" class="new-slide__busy"><Spinner size="sm"/></span>
            </span>
            <span class="new-slide__label">{{ template.label }}</span>
          </button>
        </div>

        <label v-if="showAdminInline && fitting.length < SLIDE_TEMPLATES.length" class="new-slide__admin">
          <i class="bi bi-shield-lock" title="Admin" aria-hidden="true"/>
          <input v-model="showAll" type="checkbox">
          Alle anzeigen
        </label>
      </div>
    </div>
  </div>
</template>

<style scoped>
.new-slide {
  display: flex;
  flex-direction: column;
  width: 100%;
  max-width: 66rem;
  max-height: calc(100vh - 2rem);
}

.new-slide__body {
  min-height: 0;
  overflow-y: auto;
  padding: 0.25rem;
}

.new-slide__paste {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  width: 100%;
  margin-bottom: 0.75rem;
  padding: 0.5rem 0.75rem;
  border: 1px solid var(--color-accent);
  border-radius: 10px;
  background: var(--color-accent-soft);
  font-size: 0.875rem;
  text-align: left;
}

.new-slide__paste > .bi {
  color: var(--color-accent);
}

.new-slide__paste span {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--color-text-muted);
}

.new-slide__grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(7.75rem, 1fr));
  gap: 0.5rem;
}

.new-slide__template {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.25rem;
  padding: 0.4rem 0.4rem 0.3rem;
  border: 1px solid transparent;
  border-radius: 10px;
}

.new-slide__template:hover:not(:disabled),
.new-slide__template:focus-visible {
  border-color: var(--color-accent);
  background: var(--color-accent-soft);
}

.new-slide__template:disabled,
.new-slide__paste:disabled {
  opacity: 0.6;
  cursor: wait;
}

.new-slide__icon {
  height: 1.1rem;
  font-size: 1.1rem;
  line-height: 1;
  color: var(--color-text-muted);
}

.new-slide__template:hover .new-slide__icon {
  color: var(--color-accent);
}

.new-slide__sketch {
  position: relative;
  width: 100%;
  border: 1px solid var(--color-border);
  border-radius: 7px;
}

.new-slide__busy {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  border-radius: 6px;
  background: rgba(255, 255, 255, 0.7);
}

.new-slide__label {
  min-height: 2.4em;
  font-size: 0.75rem;
  font-weight: 500;
  line-height: 1.2;
  text-align: center;
}

.new-slide__admin {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  margin-top: 0.5rem;
  font-size: 0.8125rem;
  color: var(--color-text-muted);
  cursor: pointer;
}
</style>
