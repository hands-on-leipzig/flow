<script setup lang="ts">
import {reactive} from 'vue'
import ProgramLogo from '@/components/atoms/ProgramLogo.vue'
import VolunteerStaffingFilterBar from '@/components/molecules/VolunteerStaffingFilterBar.vue'
import {EVENT_LEVELS, type AdminEventFilters, type RosterFilter} from '@/composables/useAdminEventFilters'
import {planScreen} from '@/constants/planNav'
import {PUBLICATION_LEVELS} from '@/constants/publicationLevels'
import {programDisplayName, programId} from '@/utils/eventPrograms'
import '@/assets/volunteers.css'

const props = defineProps<{
  filters: AdminEventFilters
  shown: number
  total: number
  resettable: boolean
  /** Date, level and program only. */
  basic?: boolean
}>()

defineEmits<{(e: 'reset'): void}>()

const f = reactive(props.filters)

const PUBLIC_PAGE_ICON = planScreen('/plan/publish')?.icon
const ROSTER_ICON = planScreen('/plan/volunteers/roster')?.icon

const ROSTER_OPTIONS: {id: RosterFilter; label: string}[] = [
  {id: 'empty', label: 'Liste leer'},
  {id: 'filled', label: 'Liste nicht leer'},
  {id: 'both', label: 'Beides'},
]
</script>

<template>
  <VolunteerStaffingFilterBar>
    <!-- Same order as the columns of the cockpit. -->
    <template #middle>
      <button
          type="button"
          class="glass-filter-chip"
          :class="{'glass-filter-chip--active': f.upcomingOnly}"
          :aria-pressed="f.upcomingOnly"
          @click="f.upcomingOnly = !f.upcomingOnly"
      >
        <span class="glass-filter-chip__label">Nur Zukunft</span>
      </button>
      <span class="vol-staffing-filters__sep" aria-hidden="true"/>
      <button
          v-for="level in EVENT_LEVELS"
          :key="`level-${level}`"
          type="button"
          class="glass-filter-chip"
          :class="{'glass-filter-chip--active': !f.hiddenLevels.has(level)}"
          :aria-pressed="!f.hiddenLevels.has(level)"
          :aria-label="`Level ${level}`"
          @click="f.toggleLevel(level)"
      >
        <span class="glass-filter-chip__label">{{ level }}</span>
      </button>
      <template v-if="f.showPrograms">
        <span class="vol-staffing-filters__sep" aria-hidden="true"/>
        <button
            v-for="program in f.programs"
            :key="programId(program)"
            type="button"
            class="glass-filter-chip"
            :class="{'glass-filter-chip--active': !f.hiddenPrograms.has(programId(program))}"
            :aria-pressed="!f.hiddenPrograms.has(programId(program))"
            @click="f.toggleProgram(programId(program))"
        >
          <ProgramLogo :program="program" size="chip" decorative class="glass-filter-chip__logo"/>
          <span class="glass-filter-chip__label">{{ programDisplayName(program) }}</span>
        </button>
      </template>
      <!-- Filters of a single page, each group starts with a separator. -->
      <slot/>
      <template v-if="!basic">
        <span class="vol-staffing-filters__sep" aria-hidden="true"/>
        <button
            type="button"
            class="glass-filter-chip"
            :class="{'glass-filter-chip--active': f.withoutPlanOnly}"
            :aria-pressed="f.withoutPlanOnly"
            @click="f.withoutPlanOnly = !f.withoutPlanOnly"
        >
          <span class="glass-filter-chip__label">Noch ohne Plan</span>
        </button>
        <span class="vol-staffing-filters__sep" aria-hidden="true"/>
        <div class="inline-flex flex-wrap gap-2 items-center" role="group" aria-label="Öffentliche Seite">
          <i class="bi glass-filter-chip__icon" :class="PUBLIC_PAGE_ICON" title="Öffentliche Seite" aria-hidden="true"/>
          <button
              v-for="option in PUBLICATION_LEVELS"
              :key="`publication-${option.id}`"
              type="button"
              class="glass-filter-chip"
              :class="{'glass-filter-chip--active': !f.hiddenPublications.has(option.id)}"
              :aria-pressed="!f.hiddenPublications.has(option.id)"
              @click="f.togglePublication(option.id)"
          >
            <span class="glass-filter-chip__label">{{ option.level === 4 ? 'Volle Details' : option.name }}</span>
          </button>
        </div>
        <span class="vol-staffing-filters__sep" aria-hidden="true"/>
        <div class="inline-flex flex-wrap gap-2 items-center" role="radiogroup" aria-label="Helfer:innenliste">
          <i class="bi glass-filter-chip__icon" :class="ROSTER_ICON" title="Helfer:innenliste" aria-hidden="true"/>
          <button
              v-for="option in ROSTER_OPTIONS"
              :key="option.id"
              type="button"
              role="radio"
              class="glass-filter-chip"
              :class="{'glass-filter-chip--active': f.roster === option.id}"
              :aria-checked="f.roster === option.id"
              @click="f.roster = option.id"
          >
            <span class="glass-filter-chip__label">{{ option.label }}</span>
          </button>
        </div>
      </template>
    </template>
    <template #trailing>
      <span class="vol-staffing-filters__sep" aria-hidden="true"/>
      <button
          type="button"
          class="glass-btn-secondary !px-3 !py-1 !text-sm inline-flex items-center gap-2"
          :disabled="!resettable"
          @click="$emit('reset')"
      >
        <i class="bi bi-arrow-counterclockwise" aria-hidden="true"/>
        Zurücksetzen
      </button>
      <span class="vol-toolbar__count vol-staffing-filters__count">{{ shown }} / {{ total }}</span>
    </template>
  </VolunteerStaffingFilterBar>
</template>
