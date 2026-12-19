<script setup lang="ts">
import {computed} from 'vue'
import CommitInput from '@/components/atoms/CommitInput.vue'
import ExtraBlockProgramPicker from '@/components/atoms/ExtraBlockProgramPicker.vue'
import ToggleSwitch from '@/components/atoms/ToggleSwitch.vue'
import IconDraggable from '@/components/icons/IconDraggable.vue'
import type {OwnAfternoonBlock} from '@/types/extraBlock'
import type {EventProgramRef} from '@/utils/eventPrograms'
import {onDurationKeydown, SLOT_DURATION_MAX, SLOT_DURATION_MIN, SLOT_DURATION_STEP} from '@/utils/extraBlockDuration'

const props = withDefaults(defineProps<{
  block: OwnAfternoonBlock
  programs: EventProgramRef[]
  /** Separate rooms: the list the block is in already is its program. */
  programFixed?: boolean
}>(), {
  programFixed: false,
})

const emit = defineEmits<{
  change: [patch: Partial<OwnAfternoonBlock>]
}>()

type MinutesField = 'buffer_before' | 'duration' | 'buffer_after'

const minuteFields: {key: MinutesField; label: string; title: string; min: number}[] = [
  {key: 'buffer_before', label: 'Davor', title: 'Pause davor in Minuten', min: 0},
  {key: 'duration', label: 'Dauer', title: 'Dauer in Minuten', min: SLOT_DURATION_MIN},
  {key: 'buffer_after', label: 'Danach', title: 'Pause danach in Minuten', min: 0},
]

const title = computed(() => props.block.name?.trim() || 'Eigener Block')

function commitMinutes(field: MinutesField, min: number, el: HTMLInputElement) {
  const steps = Math.round((Number(el.value) || 0) / SLOT_DURATION_STEP) * SLOT_DURATION_STEP
  const value = Math.min(SLOT_DURATION_MAX, Math.max(min, steps))
  el.value = String(value)
  if (value !== props.block[field]) emit('change', {[field]: value})
}

function commitText(field: 'name' | 'description' | 'link', raw: string) {
  const value = raw.trim() || null
  if (value !== props.block[field]) emit('change', {[field]: value})
}
</script>

<template>
  <div class="own-block">
    <div class="own-block__header">
      <span class="drag-handle own-block__handle" aria-label="Reihenfolge ändern">
        <IconDraggable/>
      </span>
      <CommitInput
          v-if="block.active"
          :model-value="block.name ?? ''"
          type="text"
          maxlength="255"
          placeholder="Eigener Block"
          aria-label="Titel"
          input-class="glass-input glass-input--sm liquid-surface-control own-block__title"
          @commit="commitText('name', $event)"
      />
      <span v-else class="own-block__label">{{ title }}</span>
      <ToggleSwitch
          :model-value="block.active"
          :aria-label="`${title} ein- oder ausschalten`"
          @update:model-value="emit('change', {active: $event})"
      />
    </div>

    <template v-if="block.active">
      <div class="own-block__times">
        <label v-for="field in minuteFields" :key="field.key" class="own-block__minutes" :title="field.title">
          <span>{{ field.label }}</span>
          <input
              :value="block[field.key]"
              :aria-label="field.title"
              class="glass-input glass-input--sm liquid-surface-control"
              type="number"
              :min="field.min"
              :max="SLOT_DURATION_MAX"
              :step="SLOT_DURATION_STEP"
              inputmode="none"
              @keydown="onDurationKeydown"
              @paste.prevent
              @change="commitMinutes(field.key, field.min, $event.target as HTMLInputElement)"
          />
        </label>
        <label v-if="programFixed" class="own-block__minutes" title="wichtige Zeit">
          <span>Wichtig</span>
          <span class="own-block__check">
            <input
                type="checkbox"
                aria-label="wichtige Zeit"
                :checked="block.public_time"
                @change="emit('change', {public_time: ($event.target as HTMLInputElement).checked})"
            />
          </span>
        </label>
        <ExtraBlockProgramPicker
            v-else
            class="own-block__program"
            :model-value="block.first_program"
            :programs="programs"
            :public-time="block.public_time"
            show-public-time
            match-input-height
            @update:model-value="emit('change', {first_program: $event})"
            @update:public-time="emit('change', {public_time: $event})"
        />
      </div>

      <CommitInput
          :model-value="block.description ?? ''"
          type="text"
          placeholder="Beschreibung"
          aria-label="Beschreibung"
          input-class="glass-input glass-input--sm liquid-surface-control w-full min-w-0"
          @commit="commitText('description', $event)"
      />
      <CommitInput
          :model-value="block.link ?? ''"
          type="url"
          maxlength="255"
          placeholder="https://example.com"
          aria-label="Link"
          input-class="glass-input glass-input--sm liquid-surface-control w-full min-w-0"
          @commit="commitText('link', $event)"
      />
    </template>
  </div>
</template>

<style scoped>
.own-block {
  display: flex;
  flex-direction: column;
  gap: 0.55rem;
  flex: 1;
  min-width: 0;
}

.own-block__header {
  display: flex;
  align-items: center;
  gap: 0.65rem;
}

.own-block__handle {
  display: inline-flex;
  color: var(--color-text-muted);
  cursor: grab;
  flex-shrink: 0;
}

.own-block__handle :deep(svg) {
  width: 1.15rem;
  height: 1.15rem;
}

.own-block__label {
  flex: 1;
  min-width: 0;
  font-size: 0.9375rem;
  font-weight: 600;
  color: var(--color-text-muted);
  line-height: 1.3;
}

.own-block__header :deep(.own-block__title) {
  flex: 1;
  min-width: 0;
  font-weight: 600;
}

.own-block__times {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 5rem)) auto;
  align-items: stretch;
  gap: 0.5rem;
}

.own-block__minutes {
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
  min-width: 0;
  font-size: 0.8rem;
  color: var(--color-text-muted);
}

.own-block__minutes .glass-input {
  width: 100%;
  min-width: 0;
  /* Room for three digits next to the stepper in the narrow column. */
  padding-inline: 0.5rem;
}

/* As high as the number fields, so the checkbox sits on their middle line. */
.own-block__check {
  display: flex;
  align-items: center;
  justify-content: center;
  flex: 1;
}

.own-block__program {
  justify-self: start;
  align-self: end;
}
</style>
