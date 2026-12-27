<script setup lang="ts">
/**
 * Team for the empty place of a match. A list of its own, because the options of a native select
 * cannot be bold or struck through in every browser.
 */
import {computed, nextTick, onUnmounted, ref} from 'vue'
import {Listbox, ListboxButton, ListboxOption, ListboxOptions} from '@headlessui/vue'

defineOptions({name: 'VolunteerTeamSelect'})

type Team = { number: number, name: string, noshow: boolean }

const props = defineProps<{
  modelValue: number | null
  teams: Team[]
  /** Numbers that can play here; all others are shown but cannot be chosen. */
  possible: number[]
  /** What FLOW proposes, bold. */
  proposal: number | null
  label: string
  disabled?: boolean
  compact?: boolean
}>()
const emit = defineEmits<{ 'update:modelValue': [team: number | null] }>()

const emptyLabel = 'Kein Team gefunden'
const chosen = computed(() => props.teams.find((team) => team.number === props.modelValue) ?? null)

/** The list lies on top of the page: inside the card the next card would cover it. */
const root = ref<HTMLElement | null>(null)
const place = ref<Record<string, string>>({})

function position() {
  const box = root.value?.getBoundingClientRect()
  if (!box) return
  const gap = 4
  const margin = 8
  const below = window.innerHeight - box.bottom - gap - margin
  const above = box.top - gap - margin
  const up = below < 200 && above > below
  const width = Math.min(Math.max(box.width, 224), window.innerWidth - 2 * margin)
  place.value = {
    left: `${Math.max(margin, Math.min(box.left, window.innerWidth - width - margin))}px`,
    width: `${width}px`,
    maxHeight: `${Math.min(320, up ? above : below)}px`,
    ...(up ? {bottom: `${window.innerHeight - box.top + gap}px`} : {top: `${box.bottom + gap}px`}),
  }
}

function follow() {
  position()
  window.addEventListener('scroll', position, true)
  window.addEventListener('resize', position)
}

function unfollow() {
  window.removeEventListener('scroll', position, true)
  window.removeEventListener('resize', position)
}

let open = false

/** Runs with every change of the list, but only opening and closing matter. */
function onOptions(el: unknown) {
  if (!!el === open) return
  open = !!el
  if (open) void nextTick(follow)
  else unfollow()
}

onUnmounted(unfollow)
</script>

<template>
  <Listbox
      :model-value="modelValue"
      :disabled="disabled"
      @update:model-value="(team: number | null) => team !== modelValue && emit('update:modelValue', team)"
  >
    <div ref="root" class="vt-select">
      <ListboxButton
          class="select-input vt-select__button"
          :class="{'vt-select__button--compact': compact}"
          :aria-label="`${label}: ${chosen?.name ?? emptyLabel}${chosen?.noshow ? ', No-Show' : ''}`"
          :title="chosen?.name"
          @click="position"
          @keydown="position"
      >
        <span
            :class="{
              'vt-select__noshow': chosen?.noshow,
              'vt-select__empty': !chosen,
              'vt-select__proposal': chosen && chosen.number === proposal,
            }"
        >{{ chosen?.name ?? emptyLabel }}</span>
      </ListboxButton>
      <Teleport to="body">
        <ListboxOptions :ref="onOptions" class="glass-dropdown vt-select__list" :style="place">
          <ListboxOption v-slot="{active, selected}" as="template" :value="null">
            <li class="vt-select__option" :class="{'vt-select__option--active': active}">
              <span class="vt-select__name vt-select__empty">{{ emptyLabel }}</span>
              <i v-if="selected" class="bi bi-check-lg" aria-hidden="true"/>
            </li>
          </ListboxOption>
          <ListboxOption
              v-for="team in teams"
              :key="team.number"
              v-slot="{active, selected, disabled: blocked}"
              as="template"
              :value="team.number"
              :disabled="!possible.includes(team.number)"
          >
            <li
                class="vt-select__option"
                :class="{
                  'vt-select__option--active': active,
                  'vt-select__option--blocked': blocked,
                }"
            >
              <span
                  class="vt-select__name"
                  :class="{'vt-select__noshow': team.noshow, 'vt-select__proposal': team.number === proposal}"
              >{{ team.name }}</span>
              <span v-if="team.noshow" class="sr-only">No-Show</span>
              <span v-if="team.number === proposal" class="sr-only">Vorschlag</span>
              <i v-if="selected" class="bi bi-check-lg" aria-hidden="true"/>
            </li>
          </ListboxOption>
        </ListboxOptions>
      </Teleport>
    </div>
  </Listbox>
</template>

<style scoped>
.vt-select {
  min-width: 0;
}

.vt-select__button {
  display: block;
  width: 100%;
  min-height: 2.75rem;
  padding: 0 2rem 0 0.75rem;
  background-position: right 0.55rem center;
  overflow: hidden;
  text-align: left;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.vt-select__button--compact {
  min-height: 0;
  height: 2.25rem;
  padding: 0 1.6rem 0 0.6rem;
  border-radius: var(--field-radius-sm);
  background-position: right 0.4rem center;
  background-size: 1rem;
  font-size: 0.875rem;
}

.vt-select__empty {
  font-style: italic;
  color: var(--color-text-muted);
}

.vt-select__noshow {
  text-decoration: line-through;
  opacity: 0.6;
}

.vt-select__list {
  position: fixed;
  z-index: 70;
  box-sizing: border-box;
  margin: 0;
  padding: 0.25rem;
  overflow-y: auto;
  list-style: none;
  color: var(--color-text);
  scrollbar-width: thin;
  scrollbar-color: var(--color-text-muted) transparent;
  outline: none;
}

.vt-select__option {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  min-height: 2.25rem;
  padding: 0.35rem 0.6rem;
  border-radius: var(--field-radius-sm);
  font-size: 0.9rem;
  cursor: pointer;
}

.vt-select__name {
  min-width: 0;
  overflow-wrap: anywhere;
}

.vt-select__option--active {
  background: var(--color-bg-muted);
}

.vt-select__option--blocked {
  color: var(--color-text-muted);
  opacity: 0.6;
  cursor: not-allowed;
}

.vt-select__proposal {
  font-weight: 700;
}
</style>
