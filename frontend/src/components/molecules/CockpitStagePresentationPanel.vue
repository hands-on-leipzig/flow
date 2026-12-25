<script setup lang="ts">
import {onMounted, onUnmounted, ref, watch} from 'vue'
import type {AxiosInstance} from 'axios'
import ConfirmationModal from '@/components/molecules/ConfirmationModal.vue'
import ProgramOfficialName from '@/components/atoms/ProgramOfficialName.vue'
import {programLogoAlt, programLogoSrc} from '@/utils/images'

defineOptions({name: 'CockpitStagePresentationPanel'})

type TeamOption = { id: number, name: string, team_number_hot?: string | null }
type Slot = {
  slot: number
  team: number | null
  team_name: string | null
  team_number_hot?: string | null
}
type ProgramSection = {
  program: string
  program_label: string
  logo_stem: string | null
  presentations: number
  locked: boolean
  locked_at_time: string | null
  /** False: the plan is older or has another number of presentations. */
  in_plan: boolean
  teams: TeamOption[]
  slots: Slot[]
}

const REFRESH_MS = 20_000

const props = defineProps<{
  /** API path, e.g. /cockpit/my-slug (app) or /events/1/cockpit (FLOW). */
  basePath: string
  http: AxiosInstance
  /** Smaller type and spacing for the box in FLOW. */
  compact?: boolean
  /** Change it to reload at once, e.g. after a no-show. */
  refreshKey?: number
}>()

const emptyLabel = 'Platz bleibt leer'

const programs = ref<ProgramSection[]>([])
const hasPlan = ref(true)
const loading = ref(false)
const busy = ref('')
const error = ref('')
const unlockTarget = ref<ProgramSection | null>(null)

/** Options for one slot: everything still available, minus the teams picked in
 * the other slots. A team that was picked and later marked no-show is no
 * longer offered, so it is added back for its own slot to stay visible.
 */
function teamLabel(name: string | null | undefined, hot: string | null | undefined, fallbackId?: number | null): string {
  const base = (name || '').trim() || (fallbackId != null ? `Team ${fallbackId}` : '—')
  const draht = (hot || '').trim()
  return draht ? `${base} (${draht})` : base
}

function optionsFor(section: ProgramSection, slot: Slot): TeamOption[] {
  const takenElsewhere = new Set(
    section.slots.filter((s) => s.slot !== slot.slot && s.team !== null).map((s) => s.team as number),
  )
  const options = section.teams.filter((team) => !takenElsewhere.has(team.id))

  if (slot.team !== null && !options.some((team) => team.id === slot.team)) {
    options.unshift({
      id: slot.team,
      name: slot.team_name || `Team ${slot.team}`,
      team_number_hot: slot.team_number_hot ?? null,
    })
  }

  return options
}

let requestNo = 0

async function loadState(silent = false) {
  const no = ++requestNo
  if (!silent) {
    loading.value = true
    error.value = ''
  }
  try {
    const {data} = await props.http.get(`${props.basePath}/stage-presentations/bootstrap`)
    if (no !== requestNo) return
    apply(data)
  } catch (e: any) {
    if (!silent) error.value = e?.response?.data?.error || 'Auswahl konnte nicht geladen werden.'
  } finally {
    loading.value = false
  }
}

function apply(data: any) {
  hasPlan.value = data?.has_plan !== false
  programs.value = Array.isArray(data?.programs) ? data.programs : []
}

/** Persist on every change so Moderator and Stage Crew see entries at once. */
async function saveSelection(section: ProgramSection) {
  requestNo++ // a reload still under way must not undo the choice
  busy.value = section.program
  error.value = ''
  try {
    const {data} = await props.http.put(`${props.basePath}/stage-presentations/selection`, {
      program: section.program,
      teams: section.slots.map((slot) => slot.team),
    })
    apply(data)
  } catch (e: any) {
    error.value = e?.response?.data?.error || 'Speichern fehlgeschlagen.'
    await loadState(true)
  } finally {
    busy.value = ''
  }
}

async function setLock(section: ProgramSection, locked: boolean) {
  unlockTarget.value = null
  requestNo++
  busy.value = section.program
  error.value = ''
  try {
    const {data} = await props.http.put(`${props.basePath}/stage-presentations/lock`, {
      program: section.program,
      locked,
    })
    apply(data)
  } catch (e: any) {
    error.value = e?.response?.data?.error || 'Sperren fehlgeschlagen.'
  } finally {
    busy.value = ''
  }
}

function onSlotChange(section: ProgramSection, slot: Slot, value: string) {
  slot.team = value === '' ? null : Number(value)
  const picked = section.teams.find((team) => team.id === slot.team)
  slot.team_name = picked?.name ?? null
  slot.team_number_hot = picked?.team_number_hot ?? null
  saveSelection(section)
}

watch(() => props.refreshKey, () => void loadState(true))

let refreshTimer: ReturnType<typeof setInterval> | undefined

onMounted(() => {
  loadState()
  refreshTimer = setInterval(() => {
    if (!busy.value && !unlockTarget.value) loadState(true)
  }, REFRESH_MS)
})

onUnmounted(() => {
  if (refreshTimer) clearInterval(refreshTimer)
})
</script>

<template>
  <div class="cp-stage" :class="{'cp-stage--compact': compact}">
    <p v-if="error" class="glass-alert-error !mb-0">{{ error }}</p>

    <p v-if="loading" class="cp-stage__hint">Lade…</p>
    <p v-else-if="!hasPlan" class="cp-stage__hint">Für diese Veranstaltung gibt es keinen Zeitplan.</p>
    <p v-else-if="!programs.length" class="cp-stage__hint">Keine Präsentationen geplant.</p>

    <section v-for="section in programs" :key="section.program" class="cp-stage__program">
      <header class="cp-stage__head">
        <img
            v-if="section.logo_stem"
            class="cp-stage__logo"
            :src="programLogoSrc({logo_stem: section.logo_stem})"
            :alt="programLogoAlt({logo_stem: section.logo_stem})"
        >
        <h2 class="cp-stage__title">
          <ProgramOfficialName :html="section.program_label"/>
        </h2>
      </header>

      <ol class="cp-stage__slots">
        <li v-for="slot in section.slots" :key="slot.slot" class="cp-stage__slot" :class="{'liquid-surface-inner': !compact}">
          <span class="cp-stage__slot-no">{{ slot.slot }}.</span>

          <select
              v-if="!section.locked"
              class="select-input cp-stage__select"
              :value="slot.team === null ? '' : String(slot.team)"
              :disabled="busy === section.program"
              :aria-label="`Team für Präsentation ${slot.slot}`"
              @change="onSlotChange(section, slot, ($event.target as HTMLSelectElement).value)"
          >
            <option value="">{{ emptyLabel }}</option>
            <option v-for="team in optionsFor(section, slot)" :key="team.id" :value="String(team.id)">
              {{ teamLabel(team.name, team.team_number_hot, team.id) }}
            </option>
          </select>

          <span v-else class="cp-stage__locked-team" :class="{'cp-stage__locked-team--empty': slot.team == null}">
            {{ slot.team == null ? emptyLabel : teamLabel(slot.team_name, slot.team_number_hot, slot.team) }}
          </span>
        </li>
      </ol>

      <div class="cp-stage__foot">
        <button
            v-if="!section.locked"
            type="button"
            class="glass-btn-secondary cp-stage__lock"
            :class="{'glass-btn--sm': compact}"
            :disabled="busy === section.program"
            @click="setLock(section, true)"
        >
          <i class="bi bi-lock-fill" aria-hidden="true"/>
          Sperren
        </button>

        <button
            v-else
            type="button"
            class="glass-btn-secondary cp-stage__lock"
            :class="{'glass-btn--sm': compact}"
            :disabled="busy === section.program"
            @click="unlockTarget = section"
        >
          <i class="bi bi-unlock-fill" aria-hidden="true"/>
          Entsperren
        </button>

        <p v-if="section.locked && section.locked_at_time" class="cp-stage__locked-at">
          Gesperrt um {{ section.locked_at_time }}
        </p>
      </div>
      <p v-if="section.in_plan === false" class="cp-stage__note">
        Plan neu erzeugen, damit die Teams im Zeitplan stehen.
      </p>
      <p v-else class="cp-stage__note">Gesperrt = öffentlich im Online-Zeitplan</p>
    </section>

    <ConfirmationModal
        :show="!!unlockTarget"
        type="warning"
        title="Sperre wirklich aufheben?"
        message="Die Auswahl kann dann wieder geändert werden. Bis zum nächsten Sperren stehen die Teams nicht mehr im Online-Zeitplan."
        confirm-text="Ja"
        cancel-text="Nein"
        @confirm="unlockTarget && setLock(unlockTarget, false)"
        @cancel="unlockTarget = null"
    />
  </div>
</template>

<style scoped>
.cp-stage {
  display: flex;
  flex-direction: column;
  gap: 1.25rem;
}

.cp-stage__hint {
  margin: 0;
  font-size: 0.9rem;
  color: var(--color-text-muted);
}

.cp-stage__note {
  margin: 0;
  font-size: 0.8rem;
  color: var(--color-text-muted);
}

.cp-stage__program {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
}

.cp-stage__head {
  display: flex;
  align-items: center;
  gap: 0.6rem;
}

.cp-stage__logo {
  height: 2.25rem;
  width: auto;
  flex-shrink: 0;
}

.cp-stage__title {
  margin: 0;
  font-size: 1.1rem;
  font-weight: 750;
  line-height: 1.25;
  color: var(--color-text);
}

.cp-stage__slots {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.cp-stage__slot {
  display: flex;
  align-items: center;
  gap: 0.65rem;
  padding: 0.6rem 0.75rem;
  border-radius: var(--radius);
}

.cp-stage__slot-no {
  flex-shrink: 0;
  min-width: 1.25rem;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  color: var(--color-text-muted);
}

.cp-stage__select {
  flex: 1;
  min-width: 0;
  min-height: 2.75rem;
}

.cp-stage__locked-team {
  flex: 1;
  min-width: 0;
  font-weight: 600;
  color: var(--color-text);
  overflow-wrap: anywhere;
}

.cp-stage__foot {
  display: contents;
}

.cp-stage__lock {
  width: 100%;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 0.5rem;
}

.cp-stage__lock:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.cp-stage__locked-at {
  margin: 0;
  text-align: center;
  font-size: 0.85rem;
  color: var(--color-text-muted);
  font-variant-numeric: tabular-nums;
}

.cp-stage--compact {
  gap: 1rem;
}

.cp-stage--compact .cp-stage__program {
  gap: 0.5rem;
}

.cp-stage--compact .cp-stage__logo {
  height: 1.75rem;
}

.cp-stage--compact .cp-stage__title {
  font-size: 0.95rem;
}

.cp-stage--compact .cp-stage__slot {
  gap: 0.35rem;
  min-height: 1.75rem;
  padding: 0;
  font-size: 0.875rem;
}

.cp-stage--compact .cp-stage__slots {
  gap: 0.35rem;
}

.cp-stage--compact .cp-stage__select {
  height: 2.25rem;
  min-height: 0;
  padding: 0 2rem 0 0.65rem;
  border-radius: var(--field-radius-sm);
  background-position: right 0.55rem center;
  background-size: 1rem;
  font-size: 0.875rem;
  text-overflow: ellipsis;
}

.cp-stage__locked-team--empty {
  font-weight: 400;
  color: var(--color-text-muted);
}

.cp-stage--compact .cp-stage__foot {
  display: flex;
  flex-direction: row-reverse;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.cp-stage--compact .cp-stage__lock {
  width: auto;
}
</style>
