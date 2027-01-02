<script setup>
import {computed, onMounted, ref} from 'vue'
import axios from 'axios'
import ConfirmationModal from '@/components/molecules/ConfirmationModal.vue'
import {renewLogin} from '@/keycloak.js'
import MatchPlanList from '@/components/molecules/MatchPlanList.vue'
import {showGlassToast} from '@/composables/useGlassToast'
import {useQualityMetrics} from '@/composables/useQualityMetrics'
import {FIRST_PROGRAM_CHALLENGE, FIRST_PROGRAM_FUTURE_8, tableFieldPlural} from '@/utils/tableFieldLabels'
import {formatPlanTeamNo} from '@/utils/planTeamLabel'

defineOptions({name: 'MatchPlansAdmin'})

/** @typedef {{ round: number, match_no: number, table_1: number, table_2: number, table_1_team: number, table_2_team: number }} MatchRow */

/** Programs whose plans are stored in m_match. */
const FILTER_PROGRAM_IDS = [FIRST_PROGRAM_CHALLENGE, FIRST_PROGRAM_FUTURE_8]

/** Entry of the program list for the one finale plan both programs share; stored under Challenge. */
const FINALE_OPTION = 'finale'
const FINALE_GAME_ROUNDS = 4

const {farbeQ5Stddev} = useQualityMetrics()

const programs = ref([])
/** Rows of m_supported_plan for the filtered program, with the quality of their stored plan. */
const supportedPlans = ref([])
const firstProgram = ref(FIRST_PROGRAM_FUTURE_8)
/** True while the finale plan is shown instead of a program's plans. */
const finale = ref(false)
/** False until a row on the left was clicked. */
const planSelected = ref(false)
const teams = ref(0)
const lanes = ref(0)
const tables = ref(2)
/** Without the test round. */
const gameRounds = ref(3)
/** @type {import('vue').Ref<MatchRow[]>} */
const matches = ref([])
const loading = ref(false)
const saving = ref(false)
const quality = ref(null)
const dirty = ref(false)
const comment = ref('')
const saveCommentDraft = ref('')
const showSaveCommentModal = ref(false)
/** Judging windows of the selected combination, from MatchPlanRules in the backend. */
const juryWindows = ref(null)
/** Calculated, unsaved plans by "teams-lanes-tables-rounds". */
const proposals = ref({})
/** The editor shows a proposal nobody has edited yet; it is not lost when switching rows. */
const proposalOpen = ref(false)
const proposing = ref(false)
/** {current, total} while all plans are being calculated. */
const progress = ref(null)
/** {key, attempt} of the proposal being calculated right now. */
const running = ref(null)
/** Rows the last calculation could not finish: {key, error}. */
const failedRows = ref([])
let cancelCalculation = null

const selectedProgram = computed(() =>
  programs.value.find((p) => p.id === firstProgram.value) ?? null,
)

const tablesWord = computed(() => tableFieldPlural(Number(firstProgram.value)))

const maxMatchRounds = computed(() =>
  finale.value ? FINALE_GAME_ROUNDS : Number(selectedProgram.value?.max_match_rounds ?? 3),
)

const matchesPerRound = computed(() =>
  Math.ceil(Math.max(2, Number(teams.value) || 2) / 2),
)

const roundsPresent = computed(() => {
  const set = new Set(matches.value.map((m) => Number(m.round)))
  return [...set].sort((a, b) => a - b)
})

const scoringRounds = computed(() => roundsPresent.value.filter((r) => r >= 1))

/** How many match rows a round must have (never below R1 / densest scoring round). */
function neededMatchCount() {
  const fromFormula = matchesPerRound.value
  let fromExisting = 0
  for (const r of scoringRounds.value) {
    fromExisting = Math.max(fromExisting, matchesForRound(r).length)
  }
  // Include TR in case scoring rounds are empty/short
  fromExisting = Math.max(fromExisting, matchesForRound(0).length)
  return Math.max(fromFormula, fromExisting)
}

const canAddRound = computed(() => {
  const max = Math.max(...scoringRounds.value, 0)
  return max < maxMatchRounds.value
})

const canRemoveRound = computed(() => scoringRounds.value.length > 1)

const selectablePrograms = computed(() => [
  ...programs.value.filter((program) => FILTER_PROGRAM_IDS.includes(Number(program.id))),
  {id: FINALE_OPTION, display_name: 'Finale (Challenge und Future)'},
])

const programSelection = computed(() => (finale.value ? FINALE_OPTION : firstProgram.value))

function planKey(row) {
  return `${row.teams}-${row.lanes}-${row.tables}-${row.game_rounds}`
}

const selectedKey = computed(() =>
  planSelected.value ? `${teams.value}-${lanes.value}-${tables.value}-${gameRounds.value}` : null,
)

const selectedRow = computed(() =>
  supportedPlans.value.find((row) => planKey(row) === selectedKey.value) ?? null,
)

const existsInDb = computed(() => Boolean(selectedRow.value?.quality))

/** Teams in the last judging round if it is not full and has its own window, else 0. */
const partialJuryTeams = computed(() => {
  const rounds = Object.values(juryWindows.value?.rounds ?? {})
  const rest = rounds.map((r) => r.now.length).find((count) => count > 0 && count < lanes.value) ?? 0
  return rest === juryWindows.value?.last ? 0 : rest
})

function emptyMatch(round, matchNo, pair = [1, 2]) {
  return {
    round,
    match_no: matchNo,
    table_1: pair[0],
    table_2: pair[1],
    table_1_team: 0,
    table_2_team: 0,
  }
}

function buildEmptyPlan() {
  /** @type {MatchRow[]} */
  const rows = []
  const per = matchesPerRound.value
  for (let round = 0; round <= gameRounds.value; round++) {
    for (let i = 1; i <= per; i++) {
      // Start every slot on pair 1–2; user moves to 3–4 when needed.
      rows.push(emptyMatch(round, i, [1, 2]))
    }
  }
  return rows
}

function matchesForRound(round) {
  const r = Number(round)
  return matches.value
    .filter((m) => Number(m.round) === r)
    .slice()
    .sort((a, b) => Number(a.match_no) - Number(b.match_no))
}

function roundLabel(round) {
  return round === 0 ? 'Testrunde (TR)' : `Runde ${round}`
}

function isPair34(match) {
  return Number(match.table_1) === 3 && Number(match.table_2) === 4
}

/** Active pair inputs: always T1–T2 when only 2 tables; otherwise by stored pair. */
function showsPair12(match) {
  return tables.value === 2 || !isPair34(match)
}

function showsPair34(match) {
  return tables.value === 4 && isPair34(match)
}

function duplicateTeamsInRound(round) {
  const counts = new Map()
  for (const m of matchesForRound(round)) {
    for (const t of [m.table_1_team, m.table_2_team]) {
      const n = Number(t)
      if (!Number.isFinite(n) || n <= 0) continue
      counts.set(n, (counts.get(n) ?? 0) + 1)
    }
  }
  const dups = new Set()
  for (const [t, c] of counts) {
    if (c > 1) dups.add(t)
  }
  return dups
}

function teamClass(round, matchNo, team) {
  const n = Number(team)
  if (!Number.isFinite(n) || n <= 0) return ''
  const classes = []
  if (duplicateTeamsInRound(round).has(n)) classes.push('team-num--dup')

  const window = juryWindows.value?.rounds[round]
  const no = Number(matchNo)
  if (window?.now.includes(n) && no >= window.now_from) {
    classes.push('team-num--jury-now')
  } else if (window?.next.includes(n) && no <= window.next_to) {
    classes.push('team-num--jury-next')
  }
  return classes.join(' ')
}

/** The open question, with `resolve` taking the answer. */
const question = ref(null)

/** Asks in the shared dialog and waits for the answer. */
function ask(content) {
  return new Promise((resolve) => {
    question.value = {type: 'danger', ...content, resolve}
  })
}

function answer(yes) {
  question.value?.resolve(yes)
  question.value = null
}

async function confirmDiscard() {
  if (!dirty.value) return true
  return ask({
    title: 'Änderungen verwerfen?',
    message: 'Die ungespeicherten Änderungen am Plan gehen verloren.',
    confirmText: 'Verwerfen',
  })
}

async function onProgramSelect(event) {
  const value = event.target.value
  // Shows the old program until the change is certain.
  event.target.value = String(programSelection.value)
  if (!await confirmDiscard()) return
  finale.value = value === FINALE_OPTION
  firstProgram.value = finale.value ? FIRST_PROGRAM_CHALLENGE : Number(value)
  planSelected.value = false
  dirty.value = false
  supportedPlans.value = []
  proposals.value = {}
  failedRows.value = []
  proposalOpen.value = false
  try {
    await loadSupportedPlans()
  } catch (e) {
    showGlassToast(e?.response?.data?.error || 'Liste konnte nicht geladen werden', 'error')
  }
}

function parseTeamField(match, key, event) {
  const raw = String(event.target.value).trim()
  if (raw === '') {
    match[key] = 0
    event.target.value = '0'
    onTeamEdit()
    return
  }
  const n = Number(raw)
  if (!Number.isFinite(n) || n < 0 || n > teams.value || !Number.isInteger(n)) {
    event.target.value = String(match[key] ?? 0)
    return
  }
  match[key] = n
  event.target.value = String(n)
  onTeamEdit()
}

function addRound() {
  if (!canAddRound.value) return
  const scoring = scoringRounds.value
  const nextRound = (scoring.length ? Math.max(...scoring.map(Number)) : 0) + 1
  if (nextRound > maxMatchRounds.value) return

  const per = neededMatchCount()
  const template = matchesForRound(1)
  const added = []
  for (let matchNo = 1; matchNo <= per; matchNo++) {
    const src = template.find((m) => Number(m.match_no) === matchNo)
    let pair = [1, 2]
    if (tables.value === 4 && src) {
      const t1 = Number(src.table_1)
      const t2 = Number(src.table_2)
      if (t1 === 3 && t2 === 4) {
        pair = [3, 4]
      } else if (t1 === 1 && t2 === 2) {
        pair = [1, 2]
      } else {
        pair = [1, 2]
      }
    }
    added.push(emptyMatch(nextRound, matchNo, pair))
  }
  matches.value = matches.value.concat(added)
  dirty.value = true
  void refreshQuality()
}

function removeLastRound() {
  if (!canRemoveRound.value) return
  const last = Math.max(...scoringRounds.value)
  if (last <= 1) return
  matches.value = matches.value.filter((m) => m.round !== last)
  dirty.value = true
  void refreshQuality()
}

/** Clear all team slots; keep round/match/table structure. */
function clearAllMatches() {
  matches.value = matches.value.map((m) => ({
    ...m,
    table_1_team: 0,
    table_2_team: 0,
  }))
  dirty.value = true
  void refreshQuality()
}

/** Copy R1 onto TR 1:1 (teams + table pairs per match_no). */
function copyR1ToTr() {
  const r1 = matchesForRound(1)
  if (!r1.length) return

  const byNo = new Map(r1.map((m) => [Number(m.match_no), m]))
  const trNos = new Set(matchesForRound(0).map((m) => Number(m.match_no)))

  // Update existing TR rows from R1
  matches.value = matches.value.map((m) => {
    if (Number(m.round) !== 0) return m
    const src = byNo.get(Number(m.match_no))
    if (!src) return m
    return {
      ...m,
      table_1: Number(src.table_1),
      table_2: Number(src.table_2),
      table_1_team: Number(src.table_1_team),
      table_2_team: Number(src.table_2_team),
    }
  })

  // Add any R1 match_nos missing from TR
  const extras = []
  for (const src of r1) {
    const no = Number(src.match_no)
    if (trNos.has(no)) continue
    extras.push({
      round: 0,
      match_no: no,
      table_1: Number(src.table_1),
      table_2: Number(src.table_2),
      table_1_team: Number(src.table_1_team),
      table_2_team: Number(src.table_2_team),
    })
  }
  if (extras.length) {
    matches.value = matches.value.concat(extras)
  }

  // Drop TR rows that have no counterpart in R1 (keep 1:1)
  const r1Nos = new Set(r1.map((m) => Number(m.match_no)))
  matches.value = matches.value.filter(
    (m) => Number(m.round) !== 0 || r1Nos.has(Number(m.match_no)),
  )

  dirty.value = true
  void refreshQuality()
}

function moveMatch(round, matchNo, direction) {
  const swapWith = matchNo + direction
  const per = matchesPerRound.value
  if (swapWith < 1 || swapWith > per) return
  const a = matches.value.find((m) => m.round === round && m.match_no === matchNo)
  const b = matches.value.find((m) => m.round === round && m.match_no === swapWith)
  if (!a || !b) return
  const aTeams = {table_1_team: a.table_1_team, table_2_team: a.table_2_team, table_1: a.table_1, table_2: a.table_2}
  a.table_1_team = b.table_1_team
  a.table_2_team = b.table_2_team
  a.table_1 = b.table_1
  a.table_2 = b.table_2
  b.table_1_team = aTeams.table_1_team
  b.table_2_team = aTeams.table_2_team
  b.table_1 = aTeams.table_1
  b.table_2 = aTeams.table_2
  dirty.value = true
  void refreshQuality()
}

function togglePair(match) {
  if (tables.value !== 4) return
  if (isPair34(match)) {
    match.table_1 = 1
    match.table_2 = 2
  } else {
    match.table_1 = 3
    match.table_2 = 4
  }
  dirty.value = true
  void refreshQuality()
}

function swapTeamsInMatch(match) {
  const a = match.table_1_team
  match.table_1_team = match.table_2_team
  match.table_2_team = a
  dirty.value = true
  void refreshQuality()
}

function onTeamEdit() {
  dirty.value = true
  void refreshQuality()
}

async function loadPrograms() {
  const {data} = await axios.get('/admin/match-plans/programs')
  programs.value = data.programs ?? []
}

async function loadSupportedPlans() {
  const {data} = await axios.get('/admin/match-plans/supported', {
    params: {first_program: firstProgram.value, finale: finaleParam()},
  })
  supportedPlans.value = data.plans ?? []
}

/** Open the stored plan of a row, or its proposal. */
async function openPlan(row, proposal = null) {
  if (loading.value || !await confirmDiscard()) return
  loading.value = true
  try {
    const {data} = await axios.get('/admin/match-plans', {
      params: keyParams(row),
    })
    teams.value = row.teams
    lanes.value = row.lanes
    tables.value = row.tables
    gameRounds.value = row.game_rounds
    juryWindows.value = data.jury_windows
    comment.value = proposal ? proposalComment() : (data.comment ?? '')
    const rows = proposal?.matches ?? (data.exists ? data.matches : null)
    matches.value = rows
      ? rows.map((m) => ({
          round: Number(m.round),
          match_no: Number(m.match_no),
          table_1: Number(m.table_1),
          table_2: Number(m.table_2),
          table_1_team: Number(m.table_1_team),
          table_2_team: Number(m.table_2_team),
        }))
      : buildEmptyPlan()
    planSelected.value = true
    proposalOpen.value = proposal !== null
    dirty.value = false
    quality.value = null
    void refreshQuality()
  } catch (e) {
    showGlassToast(e?.response?.data?.error || 'Laden fehlgeschlagen', 'error')
  } finally {
    loading.value = false
  }
}

function proposalComment() {
  return `Automatisch erzeugt, ${new Date().toLocaleDateString('de-DE', {day: '2-digit', month: '2-digit', year: 'numeric'})}`
}

/** 1 or 0: the backend reads it as a boolean, also from a query string. */
function finaleParam() {
  return finale.value ? 1 : 0
}

function keyParams(row) {
  return {
    first_program: firstProgram.value,
    finale: finaleParam(),
    teams: row.teams,
    lanes: row.lanes,
    tables: row.tables,
    game_rounds: row.game_rounds,
  }
}

async function fetchProposal(row, signal, attempt = 1) {
  running.value = {key: planKey(row), attempt}
  let data
  try {
    ({data} = await axios.post('/admin/match-plans/propose', keyParams(row), {signal}))
  } finally {
    running.value = null
  }
  proposals.value = {...proposals.value, [planKey(row)]: data}
  failedRows.value = failedRows.value.filter((failed) => failed.key !== planKey(row))
  return data
}

function dropProposal(key) {
  const rest = {...proposals.value}
  delete rest[key]
  proposals.value = rest
}

async function proposeSelected() {
  const row = selectedRow.value
  if (!row || !await confirmDiscard()) return
  dirty.value = false
  proposing.value = true
  try {
    const proposal = await fetchProposal(row)
    // The user may have moved on to another row; the proposal stays in the list.
    if (selectedKey.value !== planKey(row)) return
    await openPlan(row, proposal)
    showGlassToast(
      proposal.better ? 'Vorschlag geladen, noch nicht gespeichert' : 'Vorschlag geladen, aber nicht besser als der gespeicherte Plan',
      proposal.better ? 'success' : 'info',
    )
  } catch (e) {
    showGlassToast(e?.response?.data?.error || 'Vorschlag konnte nicht berechnet werden', 'error')
  } finally {
    proposing.value = false
  }
}

/** One row of the batch, with a second try. Returns the error text or null; throws only on cancel. */
async function tryProposal(row, signal) {
  for (let attempt = 1; ; attempt++) {
    try {
      await renewLogin()
      await fetchProposal(row, signal, attempt)
      return null
    } catch (e) {
      if (axios.isCancel(e)) throw e
      if (attempt === 2) return e?.response?.data?.error || 'Server nicht erreichbar oder Fehler bei der Berechnung'
    }
  }
}

/** All rows, or after a run with errors only the ones that failed. */
async function calculateAll() {
  const retryKeys = failedRows.value.map((row) => row.key)
  const rows = supportedPlans.value.filter(
    (row) => !row.problem && (!retryKeys.length || retryKeys.includes(planKey(row))),
  )
  const controller = new AbortController()
  cancelCalculation = () => controller.abort()
  try {
    for (const [index, row] of rows.entries()) {
      progress.value = {current: index + 1, total: rows.length}
      const error = await tryProposal(row, controller.signal)
      const key = planKey(row)
      if (error) {
        failedRows.value = [...failedRows.value.filter((failed) => failed.key !== key), {key, error}]
      }
    }
    const failed = failedRows.value.length
    showGlassToast(
      failed
        ? `${failed} von ${rows.length} Vorschlägen konnten nicht berechnet werden`
        : `${rows.length} Vorschläge berechnet, noch nicht gespeichert`,
      failed ? 'error' : 'success',
    )
  } catch (e) {
    if (!axios.isCancel(e)) throw e
  } finally {
    progress.value = null
    cancelCalculation = null
  }
}

async function adoptBetter() {
  const rows = supportedPlans.value.filter((row) => proposals.value[planKey(row)]?.better)
  const replaced = rows.filter((row) => row.quality).length
  if (!await confirmDiscard()) return
  const ok = await ask({
    type: replaced ? 'danger' : 'info',
    title: 'Vorschläge speichern?',
    message: `${rows.length} Vorschläge werden in der DB gespeichert. ${replaced ? `Davon überschreiben ${replaced} einen vorhandenen Plan.` : 'Vorhandene Pläne werden nicht überschrieben.'}`,
    confirmText: 'Speichern',
  })
  if (!ok) return
  saving.value = true
  let saved = 0
  try {
    for (const row of rows) {
      const key = planKey(row)
      await axios.put('/admin/match-plans', {
        ...keyParams(row),
        comment: proposalComment(),
        matches: proposals.value[key].matches,
      })
      dropProposal(key)
      saved++
    }
    showGlassToast(`${saved} Vorschläge gespeichert`, 'success')
  } catch (e) {
    showGlassToast(
      `${saved} von ${rows.length} gespeichert. ${e?.response?.data?.error || 'Speichern fehlgeschlagen'}`,
      'error',
    )
  } finally {
    saving.value = false
  }
  try {
    await loadSupportedPlans()
    dirty.value = false
    if (selectedRow.value) await openPlan(selectedRow.value)
  } catch {
    showGlassToast('Liste konnte nicht geladen werden', 'error')
  }
}

async function saveToDb() {
  if (existsInDb.value) {
    const ok = await ask({
      title: 'Vorhandenen Plan überschreiben?',
      message: `Den Plan für ${finale.value ? 'das Finale' : `Programm ${firstProgram.value}`}, ${teams.value} Teams, ${lanes.value} Lanes, ${tables.value} ${tablesWord.value}, ${gameRounds.value} Spielrunden gibt es schon. Er wird überschrieben.`,
      confirmText: 'Überschreiben',
    })
    if (!ok) return
  }
  saveCommentDraft.value = comment.value ?? ''
  showSaveCommentModal.value = true
}

function cancelSaveComment() {
  showSaveCommentModal.value = false
}

async function confirmSaveComment() {
  comment.value = saveCommentDraft.value ?? ''
  showSaveCommentModal.value = false
  saving.value = true
  try {
    const {data} = await axios.put('/admin/match-plans', {
      first_program: firstProgram.value,
      finale: finaleParam(),
      teams: teams.value,
      lanes: lanes.value,
      tables: tables.value,
      game_rounds: gameRounds.value,
      comment: comment.value,
      matches: matches.value,
    })
    comment.value = data.comment ?? comment.value
    dirty.value = false
    proposalOpen.value = false
    dropProposal(selectedKey.value)
    await loadSupportedPlans()
    showGlassToast(`Gespeichert (${data.matches?.length ?? 0} Zeilen)`, 'success')
  } catch (e) {
    showGlassToast(e?.response?.data?.error || 'Speichern fehlgeschlagen', 'error')
  } finally {
    saving.value = false
  }
}

async function deleteFromDb() {
  if (!existsInDb.value) {
    showGlassToast('Kein Plan in der DB für diesen Schlüssel', 'info')
    return
  }
  const ok = await ask({
    title: 'Plan löschen?',
    message: `Der Plan für ${teams.value} Teams, ${lanes.value} Lanes, ${tables.value} ${tablesWord.value}, ${gameRounds.value} Spielrunden wird aus der DB gelöscht. Das lässt sich nicht rückgängig machen.`,
    confirmText: 'Löschen',
  })
  if (!ok) return
  try {
    await axios.delete('/admin/match-plans', {
      data: {
        first_program: firstProgram.value,
        finale: finaleParam(),
        teams: teams.value,
        lanes: lanes.value,
        tables: tables.value,
        game_rounds: gameRounds.value,
      },
    })
    comment.value = ''
    dropProposal(selectedKey.value)
    proposalOpen.value = false
    await loadSupportedPlans()
    showGlassToast('Plan gelöscht', 'success')
  } catch (e) {
    showGlassToast(e?.response?.data?.error || 'Löschen fehlgeschlagen', 'error')
  }
}

let qualityTimer = null
async function refreshQuality() {
  if (qualityTimer) clearTimeout(qualityTimer)
  qualityTimer = setTimeout(async () => {
    try {
      const {data} = await axios.post('/admin/match-plans/quality', {
        first_program: firstProgram.value,
        finale: finaleParam(),
        teams: teams.value,
        lanes: lanes.value,
        tables: tables.value,
        game_rounds: gameRounds.value,
        matches: matches.value,
      })
      quality.value = data
    } catch {
      quality.value = null
    }
  }, 200)
}

function formatTeam(n) {
  return n === 0 || n === null || n === undefined ? '–' : String(n)
}

function formatMatchTeam(n) {
  return formatPlanTeamNo(n) || '–'
}

onMounted(async () => {
  try {
    await Promise.all([loadPrograms(), loadSupportedPlans()])
  } catch (e) {
    showGlassToast(e?.response?.data?.error || 'Initialisierung fehlgeschlagen', 'error')
  }
})

</script>

<template>
  <div class="match-plans-admin">
    <!-- Left: supported combinations -->
    <MatchPlanList
      :programs="selectablePrograms"
      :program-selection="programSelection"
      :first-program="firstProgram"
      :tables-word="tablesWord"
      :plans="supportedPlans"
      :proposals="proposals"
      :selected-key="selectedKey"
      :proposal-open="proposalOpen"
      :progress="progress"
      :running="running"
      :failed-rows="failedRows"
      :busy="proposing || saving"
      @change-program="onProgramSelect"
      @select="openPlan($event)"
      @select-proposal="openPlan($event, proposals[planKey($event)])"
      @calculate-all="calculateAll"
      @cancel="cancelCalculation?.()"
      @adopt-better="adoptBetter"
    />

    <div v-if="!planSelected" class="text-sm text-[var(--color-text-muted)]">
      Links eine Zeile anklicken, um den Matchplan zu laden.
    </div>

    <!-- Right: editor for the selected combination -->
    <div v-else class="min-w-0 space-y-6">
    <!-- Section 1: Plan header -->
    <section class="glass-card liquid-surface-inner !p-4 space-y-3">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="font-semibold">
          {{ teams }} Teams · {{ lanes }} {{ lanes === 1 ? 'Lane' : 'Lanes' }} · {{ tables }} {{ tablesWord }} · {{ gameRounds }} Spielrunden
        </div>
        <div class="flex flex-wrap gap-2">
          <button
            type="button"
            class="glass-btn-secondary !px-3 !py-1.5 !text-sm"
            :disabled="proposing || saving || progress !== null || Boolean(selectedRow?.problem)"
            :title="selectedRow?.problem || 'Berechnet einen Plan, etwa 10 Sekunden. Gespeichert wird nichts.'"
            @click="proposeSelected"
          >
            {{ proposing ? 'Berechne…' : 'Vorschlag erzeugen' }}
          </button>
          <button type="button" class="glass-btn-accent !px-3 !py-1.5 !text-sm" :disabled="saving" @click="saveToDb">
            In DB speichern
          </button>
          <button type="button" class="glass-btn-secondary !px-3 !py-1.5 !text-sm" :disabled="!existsInDb" @click="deleteFromDb">
            Löschen
          </button>
        </div>
      </div>
      <p v-if="!existsInDb" class="text-sm text-amber-700">
        Für diese Kombination gibt es noch keinen eigenen Plan.
      </p>
      <p v-if="proposalOpen" class="text-sm font-semibold">Vorschlag, noch nicht gespeichert</p>
      <p v-if="dirty" class="text-sm text-[var(--color-text-muted)]">Ungespeicherte Änderungen</p>
      <div v-if="comment" class="text-sm">
        <span class="font-semibold text-[var(--color-text-muted)]">Kommentar:</span>
        <span class="ml-1 whitespace-pre-wrap">{{ comment }}</span>
      </div>
      <div v-else class="text-sm text-[var(--color-text-muted)]">Kein Kommentar</div>
    </section>

    <!-- Section 2: Match grid -->
    <section class="glass-card liquid-surface-inner !p-4 space-y-4">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <div class="text-sm font-semibold text-[var(--color-text-muted)]">Matches pro Runde</div>
        <div class="flex flex-wrap gap-2">
          <button type="button" class="glass-btn-secondary !px-3 !py-1 !text-sm" @click="clearAllMatches">
            Alles Löschen
          </button>
          <button type="button" class="glass-btn-secondary !px-3 !py-1 !text-sm" @click="copyR1ToTr">
            R1 → TR
          </button>
          <button type="button" class="glass-btn-secondary !px-3 !py-1 !text-sm" :disabled="!canAddRound" @click="addRound">
            + Runde
          </button>
          <button type="button" class="glass-btn-secondary !px-3 !py-1 !text-sm" :disabled="!canRemoveRound" @click="removeLastRound">
            − Letzte Runde
          </button>
        </div>
      </div>
      <div class="match-jury-legend text-sm">
        <div class="match-jury-legend__row">
          <span class="match-jury-swatch match-jury-swatch--now" aria-hidden="true"></span>
          <span v-if="finale">
            In der <strong>ersten</strong> Juryrunde des Blocks: spielt {{ juryWindows?.last === 1 ? 'im letzten Match' : `in den letzten ${juryWindows?.last} Matches` }}
          </span>
          <span v-else>
            Während <strong>dieser</strong> Runde bei der Jury: spielt {{ juryWindows?.last === 1 ? 'im letzten Match' : `in den letzten ${juryWindows?.last} Matches` }}
            <template v-if="partialJuryTeams">
              (letzte Juryrunde mit {{ partialJuryTeams }} {{ partialJuryTeams === 1 ? 'Team: letztes Match' : `Teams: letzte ${partialJuryTeams} Matches` }})
            </template>
          </span>
        </div>
        <div class="match-jury-legend__row">
          <span class="match-jury-swatch match-jury-swatch--next" aria-hidden="true"></span>
          <span v-if="finale">In der <strong>zweiten</strong> Juryrunde des Blocks: spielt {{ juryWindows?.first === 1 ? 'im ersten Match' : `in den ersten ${juryWindows?.first} Matches` }}</span>
          <span v-else><strong>Nach</strong> dieser Runde bei der Jury: spielt {{ juryWindows?.first === 1 ? 'im ersten Match' : `in den ersten ${juryWindows?.first} Matches` }}</span>
        </div>
        <div v-if="finale" class="match-jury-legend__row">
          <span>Je zwei Juryrunden laufen neben einer Runde. Challenge spielt Runde 1–3, Future dazu Runde 4 ohne Jury.</span>
        </div>
      </div>

      <div class="flex flex-row gap-4 overflow-x-auto pb-2">
        <div v-for="round in roundsPresent" :key="round" class="min-w-max">
          <div class="text-sm font-semibold text-[var(--color-text-muted)] mb-1">
            {{ roundLabel(round) }}
          </div>
          <table class="table-auto text-sm border-collapse glass-list match-grid">
            <thead class="bg-[color-mix(in_srgb,var(--color-bg-muted)_70%,transparent)]">
              <tr>
                <th class="px-0.5 py-1"></th>
                <th class="px-1 py-1">T1 ↔ T2</th>
                <th class="px-1 py-1" :class="tables === 2 ? 'opacity-40' : ''">T3 ↔ T4</th>
                <th v-if="tables === 4" class="px-0.5 py-1"></th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="match in matchesForRound(round)"
                :key="`${round}-${match.match_no}`"
                class="border-t"
              >
                <td class="px-0.5 py-0.5 whitespace-nowrap">
                  <button
                    type="button"
                    class="px-0.5 text-[var(--color-text-muted)] hover:text-[var(--color-text)]"
                    title="Nach oben"
                    :disabled="match.match_no <= 1"
                    @click="moveMatch(round, match.match_no, -1)"
                  >↑</button>
                  <button
                    type="button"
                    class="px-0.5 text-[var(--color-text-muted)] hover:text-[var(--color-text)]"
                    title="Nach unten"
                    :disabled="match.match_no >= matchesPerRound"
                    @click="moveMatch(round, match.match_no, 1)"
                  >↓</button>
                </td>
                <td class="px-0.5 py-0.5">
                  <div v-if="showsPair12(match)" class="match-pair">
                    <input
                      type="text"
                      inputmode="numeric"
                      maxlength="2"
                      class="team-num"
                      :class="teamClass(round, match.match_no, match.table_1_team)"
                      :value="match.table_1_team"
                      @change="parseTeamField(match, 'table_1_team', $event)"
                    />
                    <button
                      type="button"
                      class="swap-btn"
                      title="Teams tauschen"
                      @click="swapTeamsInMatch(match)"
                    >⇄</button>
                    <input
                      type="text"
                      inputmode="numeric"
                      maxlength="2"
                      class="team-num"
                      :class="teamClass(round, match.match_no, match.table_2_team)"
                      :value="match.table_2_team"
                      @change="parseTeamField(match, 'table_2_team', $event)"
                    />
                  </div>
                  <span v-else class="opacity-30 px-1">–</span>
                </td>
                <td class="px-0.5 py-0.5" :class="tables === 2 ? 'opacity-40' : ''">
                  <div v-if="showsPair34(match)" class="match-pair">
                    <input
                      type="text"
                      inputmode="numeric"
                      maxlength="2"
                      class="team-num"
                      :class="teamClass(round, match.match_no, match.table_1_team)"
                      :value="match.table_1_team"
                      @change="parseTeamField(match, 'table_1_team', $event)"
                    />
                    <button
                      type="button"
                      class="swap-btn"
                      title="Teams tauschen"
                      @click="swapTeamsInMatch(match)"
                    >⇄</button>
                    <input
                      type="text"
                      inputmode="numeric"
                      maxlength="2"
                      class="team-num"
                      :class="teamClass(round, match.match_no, match.table_2_team)"
                      :value="match.table_2_team"
                      @change="parseTeamField(match, 'table_2_team', $event)"
                    />
                  </div>
                  <span v-else class="opacity-30 px-1">–</span>
                </td>
                <td v-if="tables === 4" class="px-0.5 py-0.5">
                  <button
                    type="button"
                    class="glass-btn-secondary !px-1.5 !py-0.5 !text-sm"
                    :title="isPair34(match) ? `${tablesWord} 1–2` : `${tablesWord} 3–4`"
                    @click="togglePair(match)"
                  >
                    {{ isPair34(match) ? '←1/2' : '3/4→' }}
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </section>

    <!-- Section 3: Quality -->
    <section class="glass-card liquid-surface-inner !p-4 space-y-4">
      <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
        <div class="font-semibold text-[var(--color-text-muted)]">Planqualität</div>
        <div v-if="quality?.pauses" title="Pausen in Matches zwischen zwei eigenen Matches, inklusive Testrunde">
          Pausen: Streuung
          <span class="pause-color" :style="{backgroundColor: farbeQ5Stddev(quality.pauses.stddev, teams)}" />
          {{ quality.pauses.stddev.toFixed(2) }} · Mittelwert {{ quality.pauses.avg.toFixed(2) }}
        </div>
      </div>

      <div v-if="quality?.violations?.length" class="text-sm text-amber-700">
        <div class="font-semibold">⚠️ Verletzte Regeln</div>
        <ul class="list-disc pl-5">
          <li v-for="text in quality.violations" :key="text">{{ text }}</li>
        </ul>
      </div>

      <div
        v-if="quality?.meeting_matrix || quality?.match_summary"
        class="flex flex-col xl:flex-row gap-4 items-start"
      >
        <div v-if="quality?.meeting_matrix" class="overflow-x-auto min-w-0">
          <div class="text-sm font-semibold text-[var(--color-text-muted)] mb-1">
            Begegnungsmatrix
          </div>
          <table class="table-auto text-sm border-collapse glass-list">
            <thead>
              <tr>
                <th class="px-1 py-1"></th>
                <th
                  v-for="col in quality.meeting_matrix.labels"
                  :key="`h-${col}`"
                  class="px-1 py-1 text-center"
                >{{ col }}</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="(row, ri) in quality.meeting_matrix.cells"
                :key="`r-${ri}`"
              >
                <th class="px-1 py-1 text-left">{{ quality.meeting_matrix.labels[ri] }}</th>
                <td
                  v-for="(cell, ci) in row"
                  :key="`c-${ri}-${ci}`"
                  class="px-1 py-1 text-center border-t"
                  :class="ri === ci ? 'bg-[color-mix(in_srgb,var(--color-bg-muted)_50%,transparent)]' : ''"
                >
                  {{ cell || '·' }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div v-if="quality?.match_summary" class="overflow-x-auto min-w-0 flex-1">
          <div class="text-sm font-semibold text-[var(--color-text-muted)] mb-1">
            Testrunde, {{ tablesWord }}, Teams gegenüber und Pausen
          </div>
          <table class="table-auto text-sm border-collapse glass-list">
            <thead class="bg-[color-mix(in_srgb,var(--color-bg-muted)_70%,transparent)]">
              <tr>
                <th class="px-2 py-1 text-left">Team</th>
                <th class="px-2 py-1">TR</th>
                <th
                  v-for="r in (quality.scoring_rounds || [])"
                  :key="`th-t-${r}`"
                  class="px-2 py-1"
                >R{{ r }}</th>
                <th class="px-2 py-1">{{ tablesWord }}</th>
                <th
                  v-for="r in (quality.scoring_rounds || [])"
                  :key="`th-o-${r}`"
                  class="px-2 py-1"
                >R{{ r }}</th>
                <th class="px-2 py-1">Teams</th>
                <th class="px-2 py-1" title="Matches zwischen zwei eigenen Matches, ab der Testrunde">Pausen</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in quality.match_summary" :key="row.team" class="border-t">
                <td class="px-2 py-1">{{ formatMatchTeam(row.team) }}</td>
                <td
                  class="text-center"
                  :class="row.q4_ok ? '' : 'text-red-600 font-semibold'"
                  :title="row.q4_ok ? undefined : 'Nicht dasselbe Match am selben Platz wie in Runde 1'"
                >{{ formatTeam(row.tr_table) }}</td>
                <td
                  v-for="r in (quality.scoring_rounds || [])"
                  :key="`td-t-${row.team}-${r}`"
                  class="text-center"
                  :class="r === 1 && !row.q4_ok ? 'text-red-600 font-semibold' : ''"
                >{{ formatTeam(row[`r${r}_table`]) }}</td>
                <td class="text-center">
                  <span :class="row.q2_ok ? '' : 'text-amber-700'">{{ row.q2_ok ? '✓' : '⚠️' }}</span>
                  {{ row.tables ?? '–' }}
                </td>
                <td
                  v-for="r in (quality.scoring_rounds || [])"
                  :key="`td-o-${row.team}-${r}`"
                  class="text-center"
                >{{ formatMatchTeam(row[`r${r}_opponent`]) }}</td>
                <td class="text-center">
                  <span :class="row.q3_ok ? '' : 'text-amber-700'">{{ row.q3_ok ? '✓' : '⚠️' }}</span>
                  {{ row.teams ?? '–' }}
                </td>
                <td class="px-2 text-center whitespace-nowrap">{{ quality.pauses?.teams[row.team]?.gaps.join(' · ') || '–' }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </section>

    </div>

    <div
      v-if="showSaveCommentModal"
      class="match-comment-overlay"
      @click.self="cancelSaveComment"
    >
      <div class="glass-modal match-comment-dialog" role="dialog" aria-labelledby="match-comment-title">
        <h3 id="match-comment-title" class="text-sm font-semibold mb-2">Kommentar vor dem Speichern</h3>
        <textarea
          v-model="saveCommentDraft"
          class="glass-input match-comment-textarea"
          rows="4"
          maxlength="5000"
          placeholder="Optionaler Kommentar zum Matchplan…"
        />
        <div class="flex flex-wrap gap-2 justify-end mt-3">
          <button type="button" class="glass-btn-secondary !px-3 !py-1.5 !text-sm" @click="cancelSaveComment">
            Abbrechen
          </button>
          <button
            type="button"
            class="glass-btn-accent !px-3 !py-1.5 !text-sm"
            :disabled="saving"
            @click="confirmSaveComment"
          >
            Speichern
          </button>
        </div>
      </div>
    </div>

    <ConfirmationModal
        :show="!!question"
        :type="question?.type || 'danger'"
        :title="question?.title || ''"
        :message="question?.message || ''"
        :confirm-text="question?.confirmText || ''"
        cancel-text="Abbrechen"
        @confirm="answer(true)"
        @cancel="answer(false)"
    />
  </div>
</template>

<style scoped>
.match-plans-admin {
  display: grid;
  grid-template-columns: max-content minmax(0, 1fr);
  gap: 1rem;
  align-items: start;
}

.pause-color {
  display: inline-block;
  width: 0.75rem;
  height: 0.75rem;
  border-radius: 0.15rem;
  vertical-align: -0.05rem;
}

@media (max-width: 1024px) {
  .match-plans-admin {
    grid-template-columns: minmax(0, 1fr);
  }
}

.match-pair {
  display: inline-flex;
  align-items: center;
  gap: 1px;
}

.team-num {
  width: 2rem;
  min-width: 2rem;
  max-width: 2rem;
  padding: 0.15rem 0;
  margin: 0;
  border: 1px solid var(--color-border);
  border-radius: 0.25rem;
  background: #fff;
  color: #111;
  font-size: 0.875rem;
  line-height: 1.25;
  text-align: center;
  font-variant-numeric: tabular-nums;
}

.team-num:focus {
  outline: 1px solid var(--color-accent, #3b82f6);
  outline-offset: 0;
}

.team-num--jury-now {
  background: #facc15;
}

.team-num--jury-next {
  background: #93c5fd;
}

.team-num--dup {
  background: #fecaca;
  border-color: #ef4444;
  color: #991b1b;
  font-weight: 600;
}

.match-jury-legend {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
  color: var(--color-text-muted);
}

.match-jury-legend__row {
  display: flex;
  align-items: flex-start;
  gap: 0.5rem;
}

.match-jury-swatch {
  flex: none;
  width: 0.9rem;
  height: 0.9rem;
  margin-top: 0.2rem;
  border: 1px solid var(--color-border);
  border-radius: 0.15rem;
}

.match-jury-swatch--now {
  background: #facc15;
}

.match-jury-swatch--next {
  background: #93c5fd;
}

.swap-btn {
  padding: 0 0.15rem;
  border: none;
  background: transparent;
  color: var(--color-text-muted);
  font-size: 0.875rem;
  line-height: 1;
  cursor: pointer;
}

.swap-btn:hover {
  color: var(--color-text);
}

.match-comment-overlay {
  position: fixed;
  inset: 0;
  z-index: 80;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 1rem;
  background: color-mix(in srgb, #000 35%, transparent);
}

.match-comment-dialog {
  width: min(28rem, 100%);
  padding: 1rem 1.25rem;
}

.match-comment-textarea {
  width: 100%;
  min-height: 6rem;
  resize: vertical;
  background: #fff;
  color: #111;
  font-size: 0.875rem;
}

</style>
