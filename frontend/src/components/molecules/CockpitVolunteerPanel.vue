<script setup lang="ts">
/** Who fills the empty place of each round (odd team count), and the switch that publishes these teams. */
import {onMounted, onUnmounted, ref, useId, watch} from 'vue'
import type {AxiosInstance} from 'axios'
import ProgramOfficialName from '@/components/atoms/ProgramOfficialName.vue'
import ToggleSwitch from '@/components/atoms/ToggleSwitch.vue'
import VolunteerTeamSelect from '@/components/atoms/VolunteerTeamSelect.vue'
import {programLogoAlt, programLogoSrc} from '@/utils/images'

defineOptions({name: 'CockpitVolunteerPanel'})

/** Teams are numbers in the plan. */
type Place = { match: number, round: number, opponent: number, possible: number[], proposal: number | null, team: number | null }
type Program = {
  program_label: string
  logo_stem: string | null
  teams: { number: number, name: string, noshow: boolean }[]
  places: Place[]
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
/** False without an empty place (even team count): then there is nothing to show. */
const emit = defineEmits<{ available: [value: boolean] }>()

const programs = ref<Program[]>([])
const isPublic = ref(false)
const loaded = ref(false)
const saving = ref(false)
const error = ref('')
const switchId = useId()

let requestNo = 0

function apply(data: any) {
  programs.value = data?.programs ?? []
  isPublic.value = !!data?.public
  loaded.value = true
  emit('available', programs.value.length > 0)
}

async function load() {
  const no = ++requestNo
  try {
    const {data} = await props.http.get(`${props.basePath}/volunteers`)
    if (no !== requestNo) return
    if (!loaded.value) error.value = ''
    apply(data)
  } catch {
    if (no !== requestNo || loaded.value) return
    error.value = 'Freiwillige Teams konnten nicht geladen werden.'
    emit('available', true)
  }
}

async function save(path: string, body: object, undo: () => void) {
  requestNo++ // a reload still under way must not undo the choice
  saving.value = true
  error.value = ''
  try {
    const {data} = await props.http.put(`${props.basePath}/volunteers/${path}`, body)
    apply(data)
  } catch {
    undo()
    error.value = 'Speichern fehlgeschlagen.'
    await load()
  } finally {
    saving.value = false
  }
}

function choose(place: Place, team: number | null) {
  const previous = place.team
  place.team = team
  void save(String(place.match), {team}, () => (place.team = previous))
}

function publish(enabled: boolean) {
  isPublic.value = enabled
  void save('public', {enabled}, () => (isPublic.value = !enabled))
}

function teamOf(program: Program, number: number) {
  return program.teams.find((team) => team.number === number)
}

/** By name; the team that plays here anyway is no choice. */
function choicesFor(program: Program, place: Place) {
  return program.teams
    .filter((team) => team.number !== place.opponent)
    .sort((a, b) => a.name.localeCompare(b.name, 'de', {numeric: true}))
}

function roundLabel(round: number): string {
  return round === 0 ? 'Testrunde' : `Runde ${round}`
}

watch(() => props.refreshKey, () => void load())

let refreshTimer: ReturnType<typeof setInterval> | undefined

onMounted(() => {
  void load()
  refreshTimer = setInterval(() => {
    if (!saving.value && document.visibilityState === 'visible') void load()
  }, REFRESH_MS)
})

onUnmounted(() => {
  if (refreshTimer) clearInterval(refreshTimer)
})
</script>

<template>
  <div class="cp-volunteer" :class="{'cp-volunteer--compact': compact}">
    <p v-if="error" class="glass-alert-error !mb-0" role="alert">{{ error }}</p>

    <template v-if="programs.length">
      <div class="cp-volunteer__public">
        <ToggleSwitch
            :model-value="isPublic"
            :disabled="saving"
            :aria-labelledby="switchId"
            @update:model-value="publish"
        />
        <span :id="switchId">Zuordnung sichtbar machen</span>
      </div>

      <section
          v-for="program in programs"
          :key="program.program_label"
          class="cp-volunteer__program"
          :class="{'glass-card liquid-surface-inner': !compact}"
      >
        <header class="cp-volunteer__head">
          <img
              v-if="program.logo_stem"
              class="cp-volunteer__logo"
              :src="programLogoSrc({logo_stem: program.logo_stem})"
              :alt="programLogoAlt({logo_stem: program.logo_stem})"
          >
          <h2 class="cp-volunteer__title">
            <ProgramOfficialName :html="program.program_label"/>
          </h2>
        </header>

        <table class="cp-volunteer__table">
          <thead>
            <tr>
              <th scope="col"><span class="sr-only">Runde</span></th>
              <th scope="col">Eingeteilt</th>
              <th scope="col">Freiwillig</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="place in program.places" :key="place.match">
              <th scope="row">{{ roundLabel(place.round) }}</th>
              <td
                  class="cp-volunteer__team"
                  :class="{'line-through opacity-50': teamOf(program, place.opponent)?.noshow}"
                  :title="teamOf(program, place.opponent)?.name"
              >
                {{ teamOf(program, place.opponent)?.name }}
              </td>
              <td>
                <VolunteerTeamSelect
                    :model-value="place.team"
                    :teams="choicesFor(program, place)"
                    :possible="place.possible"
                    :proposal="place.proposal"
                    :label="`Freiwilliges Team, ${roundLabel(place.round)}`"
                    :disabled="saving"
                    :compact="compact"
                    @update:model-value="choose(place, $event)"
                />
              </td>
            </tr>
          </tbody>
        </table>
      </section>
    </template>
  </div>
</template>

<style scoped>
.cp-volunteer {
  display: flex;
  flex-direction: column;
  gap: 1rem;
}

.cp-volunteer__public {
  display: flex;
  align-items: center;
  gap: 0.6rem;
  font-size: 0.9rem;
}

.cp-volunteer__program {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  padding: 1rem;
}

.cp-volunteer__head {
  display: flex;
  align-items: center;
  gap: 0.6rem;
}

.cp-volunteer__logo {
  height: 2.25rem;
  width: auto;
  flex-shrink: 0;
}

.cp-volunteer__title {
  margin: 0;
  font-size: 1.1rem;
  font-weight: 750;
  line-height: 1.25;
  color: var(--color-text);
}

.cp-volunteer__table {
  width: 100%;
  table-layout: fixed;
  border-collapse: collapse;
  font-size: 0.9rem;
}

.cp-volunteer__table th,
.cp-volunteer__table td {
  padding: 0.2rem 0.5rem 0.2rem 0;
  text-align: left;
  vertical-align: middle;
}

.cp-volunteer__table td:last-child {
  padding-right: 0;
}

.cp-volunteer__table th {
  font-size: 0.85rem;
  font-weight: 600;
  color: var(--color-text-muted);
}

.cp-volunteer__table th:first-child {
  width: 4.9rem;
}

.cp-volunteer__table th:last-child {
  width: 46%;
}

.cp-volunteer__team {
  overflow-wrap: anywhere;
  hyphens: auto;
  line-height: 1.25;
}

.cp-volunteer--compact .cp-volunteer__team {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.cp-volunteer--compact .cp-volunteer__program {
  gap: 0.5rem;
  padding: 0;
}

.cp-volunteer--compact .cp-volunteer__logo {
  height: 1.75rem;
}

.cp-volunteer--compact .cp-volunteer__title {
  font-size: 0.95rem;
}

.cp-volunteer--compact .cp-volunteer__table {
  font-size: 0.875rem;
}

.cp-volunteer--compact .cp-volunteer__table th {
  font-size: 0.8rem;
}

.cp-volunteer--compact .cp-volunteer__table th:last-child {
  width: 50%;
}

.cp-volunteer--compact .cp-volunteer__table th:first-child {
  width: 4.75rem;
}
</style>
