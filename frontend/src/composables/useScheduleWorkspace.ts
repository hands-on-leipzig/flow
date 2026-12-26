import { computed, ref, watch } from 'vue'
import axios from 'axios'
import { useEventStore } from '@/stores/event'
import { usePlanCacheStore } from '@/stores/planCache'
import { useDebouncedSave } from '@/composables/useDebouncedSave'
import {
  executeScheduleFlush,
  scheduleChangeDetection,
  toastActionFromKeys,
} from '@/composables/useScheduleFlush'
import { SCHEDULE_SAVE_DEBOUNCE_MS } from '@/constants/scheduleSave'
import { buildLanesIndex, type LanesIndex, type LaneRow } from '@/utils/lanesIndex'
import FllEvent from '@/models/FllEvent'
import { Parameter, ParameterCondition } from '@/models/Parameter'
import {
  notifyPlanPreviewReload,
  subscribePlanPreviewMessages,
  PLAN_PREVIEW_CHANNEL,
} from '@/utils/planPreviewSync'
import { eventPrograms, programId } from '@/utils/eventPrograms'
import {
  FIRST_PROGRAM_CHALLENGE,
  FIRST_PROGRAM_FUTURE_8,
  TABLE_FIELD_MAX_LENGTH,
  defaultTableFieldLabel,
  duplicateEffectiveTableFieldLabels,
  ensureTableFieldLabels,
  supportsTableFieldLabels,
  tableCountParamName,
  tableFieldNoun,
  tableFieldPlural,
} from '@/utils/tableFieldLabels'

const SPECIAL_KEYS = new Set([
  'e1_teams', 'e2_teams',
  'c_teams', 'c_tables', 'j_lanes',
  'f8_teams', 'f8_lanes', 'f8_fields', 'f8_extra_rounds',
  'e_mode',
  'e1_lanes', 'e2_lanes',
])

function eventStore() {
  return useEventStore()
}
function planCache() {
  return usePlanCacheStore()
}

const selectedEvent = computed<FllEvent | null>(() => eventStore().selectedEvent)
const parameters = ref<Parameter[]>([])
const displayConditions = ref<ParameterCondition[]>([])
const plans = ref<Array<{ id: number; name: string; is_chosen?: boolean }>>([])
const selectedPlanId = ref<number | null>(null)
const planLocked = ref(false)
const planLastChange = ref<string | null>(null)
const loading = ref(true)
const bootstrapped = ref(false)

const showExplore = ref(true)
const showChallenge = ref(true)
const showFuture = ref(true)

const attachedPrograms = computed(() => eventPrograms(selectedEvent.value))

const attachedProgramIds = computed(() =>
  new Set(attachedPrograms.value.map(programId).filter((id) => id > 0))
)

const isGenerating = ref(false)
const generatorError = ref<string | null>(null)
const errorDetails = ref<string | null>(null)
const previewReload = ref(0)
const countdownSeconds = ref<number | null>(null)
/** Inline plan is hidden while a dedicated pop-out window is open. */
const planPopoutOpen = ref(false)
let planPopoutWindow: Window | null = null
let popoutWatchTimer: ReturnType<typeof setInterval> | null = null
let unsubscribePopoutPresence: (() => void) | null = null

function stopPopoutWatch() {
  if (popoutWatchTimer) {
    clearInterval(popoutWatchTimer)
    popoutWatchTimer = null
  }
}

function markPopoutClosed() {
  planPopoutOpen.value = false
  planPopoutWindow = null
  stopPopoutWatch()
}

function markPopoutOpen(win?: Window | null) {
  planPopoutOpen.value = true
  if (win && !win.closed) planPopoutWindow = win
  stopPopoutWatch()
  popoutWatchTimer = setInterval(() => {
    if (planPopoutWindow && planPopoutWindow.closed) {
      markPopoutClosed()
    }
  }, 800)
}

function ensurePopoutPresenceListener() {
  if (unsubscribePopoutPresence || typeof window === 'undefined') return
  unsubscribePopoutPresence = subscribePlanPreviewMessages((message) => {
    if (message.type !== 'presence') return
    if (selectedPlanId.value && Number(message.planId) !== Number(selectedPlanId.value)) return
    if (message.status === 'closed') {
      markPopoutClosed()
      return
    }
    if (message.status === 'open' || message.status === 'ping') {
      markPopoutOpen(planPopoutWindow)
    }
  })
}

const lanesIndex = ref<LanesIndex | null>(null)
const supportedPlanData = ref<any[] | null>(null)
/** Custom names per first_program id (0-based arrays sized to table_count). */
const tableNamesByProgram = ref<Record<number, string[]>>({})
const tableCountByProgram = ref<Record<number, number>>({})
const tableDefaultNamesByProgram = ref<Record<number, string[]>>({})
const tableNameErrorsByProgram = ref<Record<number, string | null>>({})

const isSpecial = (p: Parameter) => SPECIAL_KEYS.has((p.name || '').toLowerCase())

const paramMap = computed<Record<number, Parameter>>(() => {
  const map: Record<number, Parameter> = {}
  for (const p of parameters.value) map[p.id] = p
  return map
})

const paramMapByName = computed<Record<string, Parameter>>(() => {
  const map: Record<string, Parameter> = {}
  for (const p of parameters.value) if (p.name) map[p.name] = p
  return map
})

function matchCondition(cond: ParameterCondition, other: Parameter | undefined): boolean {
  if (!other) return false
  const val = other.value

  if (cond.is === '<' || cond.is === '<=' || cond.is === '>' || cond.is === '>=') {
    const a = Number(val)
    const b = Number(cond.value)
    if (!Number.isFinite(a) || !Number.isFinite(b)) return false
    if (cond.is === '<') return a < b
    if (cond.is === '<=') return a <= b
    if (cond.is === '>') return a > b
    if (cond.is === '>=') return a >= b
  }

  if (cond.is === '=') return (val as any) == (cond.value as any)
  if (cond.is === '!=') return (val as any) != (cond.value as any)
  return false
}

const visibilityMap = computed<Record<number, boolean>>(() => {
  const map: Record<number, boolean> = {}
  for (const param of parameters.value) {
    const relevant = displayConditions.value.filter(c => c.parameter === param.id)
    const shouldHide = relevant.some(cond => matchCondition(cond, paramMap.value[cond.if_parameter]) && cond.action === 'hide')
    map[param.id] = !shouldHide
  }
  return map
})

const disabledMap = computed<Record<number, boolean>>(() => {
  const map: Record<number, boolean> = {}
  for (const param of parameters.value) {
    const relevant = displayConditions.value.filter(c => c.parameter === param.id)
    map[param.id] = relevant.some(cond => matchCondition(cond, paramMap.value[cond.if_parameter]) && cond.action === 'disable')
  }
  return map
})

function isAttachedProgramParam(param: Parameter): boolean {
  const id = Number(param.first_program || 0)
  if (id <= 0) return true
  return attachedProgramIds.value.has(id)
}

/** The finale's day-1 briefings have no dialog; their durations stay with the expert parameters. */
const FINALE_DAY_ONE_BRIEFINGS = new Set([
  'c_duration_briefing', 'r_duration_briefing', 'f8_duration_briefing', 'f8_r_duration_briefing',
])

function isFinaleDayOneBriefing(param: Parameter): boolean {
  return selectedEvent.value?.level === 3 && FINALE_DAY_ONE_BRIEFINGS.has(param.name)
}

const expertParamsByProgramId = computed(() => {
  const ids = attachedProgramIds.value
  const map: Record<number, Parameter[]> = {}
  for (const param of parameters.value) {
    if ((param.context !== 'expert' && !isFinaleDayOneBriefing(param)) || param.level === 3) continue
    const id = Number(param.first_program || 0)
    if (!ids.has(id)) continue
    if (!map[id]) map[id] = []
    map[id].push(param)
  }
  for (const list of Object.values(map)) {
    list.sort((a, b) => (a.sequence ?? 0) - (b.sequence ?? 0))
  }
  return map
})

const protectedParamsByProgramId = computed(() => {
  const ids = attachedProgramIds.value
  const map: Record<number, Parameter[]> = {}
  for (const param of parameters.value) {
    if (param.context !== 'protected' || param.level === 3) continue
    const id = Number(param.first_program || 0)
    if (!ids.has(id)) continue
    if (!map[id]) map[id] = []
    map[id].push(param)
  }
  for (const list of Object.values(map)) {
    list.sort((a, b) => (a.sequence ?? 0) - (b.sequence ?? 0))
  }
  return map
})

function isTimeParam(param: Parameter) {
  return (
    (param.type === 'time' || (param.name && param.name.toLowerCase().includes('duration'))) &&
    param.context !== 'expert' &&
    param.context !== 'briefing'
  )
}

/** Finale times (opening day 1, parties): shown on Ablauf > Zeiten. */
const finaleInputParams = computed(() =>
  parameters.value
    .filter((p: Parameter) =>
      p.level === 3 &&
      p.context === 'input' &&
      !isSpecial(p) &&
      isAttachedProgramParam(p)
    )
    .sort((a: Parameter, b: Parameter) => (a.sequence || 0) - (b.sequence || 0))
)

const finaleExpertParams = computed(() =>
  parameters.value
    .filter((p: Parameter) =>
      p.level === 3 &&
      p.context === 'expert' &&
      !isTimeParam(p) &&
      !isSpecial(p) &&
      isAttachedProgramParam(p)
    )
    .sort((a: Parameter, b: Parameter) => (a.sequence || 0) - (b.sequence || 0))
)

const finaleProtectedParams = computed(() =>
  parameters.value
    .filter((p: Parameter) =>
      p.level === 3 &&
      p.context === 'protected' &&
      !isSpecial(p) &&
      isAttachedProgramParam(p)
    )
    .sort((a: Parameter, b: Parameter) => (a.sequence || 0) - (b.sequence || 0))
)

let saveApi: ReturnType<typeof useDebouncedSave> | null = null

type ExtraBlockFlushHandler = (
  updates: Record<string, unknown>,
  options: {skipPostGeneration: boolean},
) => Promise<boolean>

let freeBlockFlushHandler: ExtraBlockFlushHandler | null = null
let slotBlockFlushHandler: ExtraBlockFlushHandler | null = null

function registerFreeBlockFlushHandler(handler: ExtraBlockFlushHandler | null) {
  freeBlockFlushHandler = handler
}

function registerSlotBlockFlushHandler(handler: ExtraBlockFlushHandler | null) {
  slotBlockFlushHandler = handler
}

async function immediateFlushAll() {
  await getSaveApi().immediateFlush()
}

/** Preserved when pending clears at flush start (while isGenerating). */
const activeFlushAction = ref<'generate' | 'update'>('generate')

/** Ablauf params → full generate; extra activities → lite update only. */
const toastAction = computed<'generate' | 'update'>(() => {
  const keys = Object.keys(getSaveApi().pendingUpdates.value)
  if (keys.length > 0) return toastActionFromKeys(keys)
  if (isGenerating.value) return activeFlushAction.value
  return 'update'
})

watch(
  () => [
    Number(paramMapByName.value['r_tables']?.value || 0),
    Number(paramMapByName.value['f8_fields']?.value || 0),
  ],
  ([rTables, f8Fields]) => {
    const resize = (fp: number, count: number) => {
      if (!supportsTableFieldLabels(fp)) return
      if (count < 1) {
        tableNamesByProgram.value = {...tableNamesByProgram.value, [fp]: []}
        tableCountByProgram.value = {...tableCountByProgram.value, [fp]: 0}
        tableDefaultNamesByProgram.value = {...tableDefaultNamesByProgram.value, [fp]: []}
        return
      }
      const prev = tableNamesByProgram.value[fp] || []
      const next = Array.from({ length: count }, (_, i) => prev[i] ?? '')
      tableNamesByProgram.value = {...tableNamesByProgram.value, [fp]: next}
      tableCountByProgram.value = {...tableCountByProgram.value, [fp]: count}
    }
    resize(FIRST_PROGRAM_CHALLENGE, rTables === 2 || rTables === 4 ? rTables : 0)
    resize(FIRST_PROGRAM_FUTURE_8, f8Fields === 2 || f8Fields === 4 ? f8Fields : 0)
  },
)

watch(isGenerating, (generating) => {
  if (generating) getSaveApi().freeze()
  else getSaveApi().unfreeze()
})

function getSaveApi() {
  if (saveApi) return saveApi
  saveApi = useDebouncedSave({
    delay: SCHEDULE_SAVE_DEBOUNCE_MS,
    isGenerating: () => isGenerating.value,
    onShowToast: (countdown) => {
      countdownSeconds.value = countdown
    },
    onHideToast: () => {
      countdownSeconds.value = null
    },
    onCountdownUpdate: (seconds) => {
      countdownSeconds.value = seconds
    },
    changeDetection: scheduleChangeDetection,
    onSave: async (updates) => {
      activeFlushAction.value = toastActionFromKeys(Object.keys(updates))
      await executeScheduleFlush(updates, {
        planId: selectedPlanId.value,
        paramMapByName: paramMapByName.value,
        isGenerating,
        generatorError,
        errorDetails,
        loading,
        setOriginal: (key, value) => getSaveApi().setOriginal(key, value),
        runFullGenerate: runGeneratorOnce,
        refreshReadiness: async () => {
          if (eventStore().selectedEvent?.id) {
            await eventStore().refreshReadiness(eventStore().selectedEvent!.id)
          }
        },
        freeBlockFlush: freeBlockFlushHandler
          ? (pending, options) => freeBlockFlushHandler!(pending, options)
          : undefined,
        slotBlockFlush: slotBlockFlushHandler
          ? (pending, options) => slotBlockFlushHandler!(pending, options)
          : undefined,
      })
    },
  })
  return saveApi
}


async function pollUntilReady(planId: number, timeoutMs = 60000, intervalMs = 1000) {
  const start = Date.now()
  while (Date.now() - start < timeoutMs) {
    const res = await axios.get(`/plans/${planId}/status`)
    const status = res.data.status
    if (status === 'done') return
    if (status === 'failed') {
      generatorError.value = 'Die Generierung ist fehlgeschlagen'
      errorDetails.value = 'Der Ablauf konnte nicht generiert werden. Bitte überprüfe die Parameter.'
      throw new Error('Generation failed')
    }
    await new Promise(resolve => setTimeout(resolve, intervalMs))
  }
  throw new Error('Timeout: Plan generation took too long')
}

async function runGeneratorOnce() {
  if (!selectedPlanId.value) return

  activeFlushAction.value = 'generate'
  generatorError.value = null
  errorDetails.value = null
  isGenerating.value = true
  try {
    await axios.post(`/plans/${selectedPlanId.value}/generate`)
    await pollUntilReady(selectedPlanId.value)
    if (selectedEvent.value?.id) {
      planCache().invalidatePlan()
      const refreshedPlan = await planCache().getPlan(selectedEvent.value.id)
      planLocked.value = Boolean(refreshedPlan?.locked)
      planLastChange.value = refreshedPlan?.last_change ?? null
    }
    previewReload.value += 1
    notifyPlanPreviewReload(selectedPlanId.value)
  } catch (error: any) {
    if (import.meta.env.DEV) console.error('Error during generation:', error)

    let errorMessage = 'Unbekannter Fehler bei der Ablauf-Generierung'
    let details: string | null = null

    if (axios.isAxiosError(error)) {
      const status = error.response?.status
      const errorData = error.response?.data
      if (status === 422) {
        errorMessage = errorData?.error || 'Die aktuelle Konfiguration wird nicht unterstützt'
        details = errorData?.details || errorData?.message || 'Ungültige Parameter-Kombination'
      } else if (status === 404) {
        errorMessage = 'Zeitplan nicht gefunden'
        details = errorData?.error || errorData?.details || `Zeitplan ${selectedPlanId.value} existiert nicht`
      } else if (status === 500) {
        errorMessage = errorData?.error || 'Fehler bei der Ablauf-Generierung'
        details = errorData?.details || errorData?.message || 'Interner Serverfehler'
      } else if (error.message === 'Timeout: Plan generation took too long') {
        errorMessage = 'Zeitüberschreitung'
        details = 'Die Generierung dauert zu lange. Bitte versuche es erneut.'
      } else if (error.code === 'ECONNABORTED' || error.code === 'ERR_NETWORK') {
        errorMessage = 'Verbindungsfehler'
        details = 'Bitte überprüfe deine Internetverbindung.'
      } else {
        errorMessage = errorData?.error || errorData?.message || error.message || errorMessage
      }
    } else if (error instanceof Error) {
      if (error.message.includes('Timeout')) {
        errorMessage = 'Zeitüberschreitung'
        details = 'Die Generierung dauert zu lange. Bitte versuche es erneut.'
      } else {
        errorMessage = error.message
      }
    }

    generatorError.value = errorMessage
    errorDetails.value = details
  } finally {
    isGenerating.value = false
    getSaveApi().unfreeze()
    if (selectedEvent.value?.id) {
      await eventStore().refreshReadiness(selectedEvent.value.id)
    }
  }
}

async function fetchParams(planId: number) {
  if (!planId) return
  loading.value = true
  try {
    const { data: rawParams } = await axios.get<Parameter[]>(`/plans/${planId}/parameters`)
    const { data: conditions } = await axios.get<ParameterCondition[]>('/parameter/condition')
    parameters.value = Array.isArray(rawParams) ? rawParams : []
    displayConditions.value = Array.isArray(conditions) ? conditions : []
    getSaveApi().setOriginals(Object.fromEntries(parameters.value.map(p => [p.name, p.value])))
    showExplore.value = Number(paramMapByName.value['e_mode']?.value || 0) > 0
    showChallenge.value = Number(paramMapByName.value['c_mode']?.value || 0) > 0
    showFuture.value = attachedPrograms.value.some(
      (p) => String(p.name || '').toUpperCase() === 'FUTURE_8',
    ) && Number(paramMapByName.value['f8_mode']?.value || 0) === 1
  } catch (err) {
    console.error('Failed to fetch params or conditions:', err)
    parameters.value = []
    displayConditions.value = []
  } finally {
    loading.value = false
  }
}

async function fetchTableNamesForProgram(firstProgram: number) {
  if (!selectedEvent.value?.id || !supportsTableFieldLabels(firstProgram)) return
  try {
    const response = await planCache().getTableNames(selectedEvent.value.id, firstProgram)
    const countFromApi = Number(response.table_count) || 0
    const countFromParam = Number(paramMapByName.value[tableCountParamName(firstProgram)]?.value || 0) || 0
    const count = countFromApi > 0 ? countFromApi : countFromParam
    const names = Array(Math.max(0, count)).fill('')
    const tables = response.table_names || []
    tables.forEach((t: any) => {
      const num = Number(t.table_number)
      if (num >= 1 && num <= names.length) {
        names[num - 1] = t.table_name ?? ''
      }
    })
    tableNamesByProgram.value = {...tableNamesByProgram.value, [firstProgram]: names}
    tableCountByProgram.value = {...tableCountByProgram.value, [firstProgram]: count}
    tableDefaultNamesByProgram.value = {
      ...tableDefaultNamesByProgram.value,
      [firstProgram]: Array.isArray(response.default_names) ? response.default_names : [],
    }
    tableNameErrorsByProgram.value = {...tableNameErrorsByProgram.value, [firstProgram]: null}
  } catch (e) {
    if (import.meta.env.DEV) console.error('Fehler beim Laden der Tisch-/Matten-Bezeichnungen:', e)
    tableNamesByProgram.value = {...tableNamesByProgram.value, [firstProgram]: []}
    tableCountByProgram.value = {...tableCountByProgram.value, [firstProgram]: 0}
    tableDefaultNamesByProgram.value = {...tableDefaultNamesByProgram.value, [firstProgram]: []}
  }
}

async function fetchTableNames() {
  if (!selectedEvent.value?.id) return
  const programs = attachedPrograms.value
    .map((p) => programId(p))
    .filter((id) => supportsTableFieldLabels(id))
  // Always try Challenge + Future if attached; also load both when params say so.
  const ids = new Set<number>(programs)
  if (Number(paramMapByName.value['c_mode']?.value || 0) > 0) ids.add(FIRST_PROGRAM_CHALLENGE)
  if (Number(paramMapByName.value['f8_mode']?.value || 0) === 1) ids.add(FIRST_PROGRAM_FUTURE_8)
  await Promise.all([...ids].map((id) => fetchTableNamesForProgram(id)))
}

function tableNamesFor(firstProgram: number): string[] {
  return tableNamesByProgram.value[firstProgram] || []
}

function tableFieldSectionTitle(firstProgram: number): string {
  return firstProgram === FIRST_PROGRAM_FUTURE_8
    ? `Bezeichnung der ${tableFieldPlural(firstProgram)}`
    : 'Bezeichnung der Robot-Game-Tische'
}

function tableFieldSlotLabel(firstProgram: number, indexZeroBased: number): string {
  const fromApi = tableDefaultNamesByProgram.value[firstProgram]?.[indexZeroBased]
  if (fromApi) {
    return fromApi
  }

  return defaultTableFieldLabel(
    firstProgram,
    indexZeroBased + 1,
    tableCountByProgram.value[firstProgram] || 0,
  )
}

async function updateTableName(firstProgram: number) {
  if (!selectedEvent.value?.id || !supportsTableFieldLabels(firstProgram)) return
  const names = [...(tableNamesByProgram.value[firstProgram] || [])]
  const trimmed = names.map((n) => (n ?? '').trim())

  for (const n of trimmed) {
    if (n.length > TABLE_FIELD_MAX_LENGTH) {
      tableNameErrorsByProgram.value = {
        ...tableNameErrorsByProgram.value,
        [firstProgram]: `Maximal ${TABLE_FIELD_MAX_LENGTH} Zeichen`,
      }
      return
    }
  }

  const dupes = duplicateEffectiveTableFieldLabels(
    firstProgram,
    trimmed,
    tableCountByProgram.value[firstProgram] || trimmed.length,
  )
  if (dupes.length > 0) {
    tableNameErrorsByProgram.value = {
      ...tableNameErrorsByProgram.value,
      [firstProgram]: `Bezeichnungen müssen eindeutig sein (${dupes.join(', ')})`,
    }
    return
  }

  tableNameErrorsByProgram.value = {...tableNameErrorsByProgram.value, [firstProgram]: null}

  try {
    await axios.put(`/table-names/${selectedEvent.value.id}`, {
      first_program: firstProgram,
      table_names: trimmed.map((name, i) => ({
        table_number: i + 1,
        table_name: name,
      })),
    })
    planCache().invalidateTableNames()
    // Keep local state; refresh cache entry for this program
    tableNamesByProgram.value = {...tableNamesByProgram.value, [firstProgram]: trimmed}
    previewReload.value += 1
  } catch (e: any) {
    if (import.meta.env.DEV) console.error('Fehler beim Speichern der Bezeichnungen:', e)
    const msg = e?.response?.data?.error || 'Speichern fehlgeschlagen'
    tableNameErrorsByProgram.value = {...tableNameErrorsByProgram.value, [firstProgram]: msg}
  }
}

async function getOrCreatePlan() {
  if (!selectedEvent.value) return
  const planData = await planCache().getPlan(selectedEvent.value.id)
  plans.value = [planData]
  selectedPlanId.value = planData.id
  planLocked.value = Boolean(planData?.locked)
  planLastChange.value = planData?.last_change ?? null
  await fetchParams(selectedPlanId.value as number)
  if (planData.existing === false) {
    planCache().invalidatePlan()
    await runGeneratorOnce()
  }
}

async function updatePlanLock(locked: boolean) {
  if (!selectedPlanId.value) return
  await axios.patch(`/plans/${selectedPlanId.value}/lock`, { locked })
  planLocked.value = locked
  if (selectedEvent.value?.id) {
    planCache().invalidatePlan()
  }
}

async function ensureLoaded() {
  ensurePopoutPresenceListener()
  if (bootstrapped.value && selectedPlanId.value && selectedEvent.value) {
    return
  }
  loading.value = true
  if (!eventStore().selectedEvent) {
    await eventStore().fetchSelectedEvent()
  }
  if (!selectedEvent.value) {
    loading.value = false
    return
  }
  await getOrCreatePlan()
  const data = await planCache().getLanesOptions()
  const rows: LaneRow[] = Array.isArray(data?.rows) ? data.rows : data
  lanesIndex.value = buildLanesIndex(rows)
  supportedPlanData.value = rows
  await Promise.all([fetchTableNames(), ensureTableFieldLabels()])
  bootstrapped.value = true
  loading.value = false
}

async function reloadForEventChange() {
  bootstrapped.value = false
  selectedPlanId.value = null
  generatorError.value = null
  errorDetails.value = null
  await ensureLoaded()
}

function handleParamUpdate(param: { name: string; value: any }) {
  const p = paramMapByName.value[param.name]
  if (!p) return
  p.value = param.value
  getSaveApi().scheduleUpdate(param.name, param.value)
}

/** Save values and generate at once, also when nothing differs. */
async function saveParamsAndGenerate(values: Record<string, number>) {
  await immediateFlushAll()
  const updates = Object.entries(values).flatMap(([name, value]) => {
    const param = paramMapByName.value[name]
    // Unchanged values stay unsaved, so they keep following the default.
    return param && Number(param.value) !== value ? [{param, value: String(value)}] : []
  })
  if (!selectedPlanId.value) return
  try {
    if (updates.length > 0) {
      await axios.post(`/plans/${selectedPlanId.value}/parameters`, {
        parameters: updates.map(({param, value}) => ({id: param.id, value})),
      })
    }
  } catch (error) {
    generatorError.value = 'Speichern fehlgeschlagen'
    errorDetails.value = 'Die Änderungen wurden nicht gespeichert. Bitte versuche es erneut.'
    return
  }
  for (const {param, value} of updates) {
    param.value = value
    getSaveApi().setOriginal(param.name, value)
  }
  await runGeneratorOnce()
}

function scheduleBlockTrigger(name: string, value: unknown) {
  const prefixedName = name.startsWith('block_') ? name : `block_${name}`
  getSaveApi().scheduleUpdate(prefixedName, value)
}

function handleBlockUpdates(updates: Array<{ name: string; value: any; triggerGenerator?: boolean }>) {
  updates.forEach((update) => scheduleBlockTrigger(update.name, update.value))
}

function scheduleExtraBlockUpdate(key: string, value: unknown) {
  getSaveApi().scheduleUpdate(key, value)
}

function cancelExtraBlockUpdate(key: string) {
  getSaveApi().cancelUpdate(key)
}

function setSaveOriginals(values: Record<string, unknown>) {
  getSaveApi().setOriginals(values)
}

function openPlanPopout() {
  if (!selectedPlanId.value) return
  ensurePopoutPresenceListener()
  // Dedicated lightweight route (no shell, no plan tabs, no event bootstrap).
  const url = `${window.location.origin}/plan/popout/${selectedPlanId.value}`
  // Feature string forces a real popup window (not a browser tab). Browsers
  // still show a minimal title bar; full chrome-less windows are blocked.
  const width = Math.min(1280, Math.max(900, window.screen.availWidth - 80))
  const height = Math.min(900, Math.max(700, window.screen.availHeight - 80))
  const left = Math.max(0, Math.round((window.screen.availWidth - width) / 2))
  const top = Math.max(0, Math.round((window.screen.availHeight - height) / 2))
  const features = [
    'popup=yes',
    `width=${width}`,
    `height=${height}`,
    `left=${left}`,
    `top=${top}`,
    'menubar=no',
    'toolbar=no',
    'location=no',
    'status=no',
    'resizable=yes',
    'scrollbars=yes',
  ].join(',')
  const win = window.open(url, 'flow-plan-preview', features)
  if (!win) {
    markPopoutClosed()
    return
  }
  markPopoutOpen(win)
  win.focus()
}

function focusPlanPopout() {
  if (planPopoutWindow && !planPopoutWindow.closed) {
    planPopoutWindow.focus()
    return
  }
  openPlanPopout()
}

function dockPlanPopout() {
  if (planPopoutWindow && !planPopoutWindow.closed) {
    try {
      planPopoutWindow.close()
    } catch {
      /* ignore */
    }
  }
  markPopoutClosed()
  // Refresh inline preview with whatever the pop-out last showed.
  previewReload.value += 1
}

export function useScheduleWorkspace() {
  const api = getSaveApi()
  return {
    selectedEvent,
    parameters,
    selectedPlanId,
    planLocked,
    planLastChange,
    loading,
    showExplore,
    showChallenge,
    showFuture,
    attachedPrograms,
    isGenerating,
    generatorError,
    errorDetails,
    previewReload,
    countdownSeconds,
    planPopoutOpen,
    lanesIndex,
    supportedPlanData,
    tableNamesByProgram,
    tableCountByProgram,
    tableNameErrorsByProgram,
    tableNamesFor,
    tableFieldSectionTitle,
    tableFieldSlotLabel,
    tableFieldNoun,
    visibilityMap,
    disabledMap,
    paramMap,
    expertParamsByProgramId,
    protectedParamsByProgramId,
    finaleInputParams,
    finaleExpertParams,
    finaleProtectedParams,
    PLAN_PREVIEW_CHANNEL,
    ensureLoaded,
    reloadForEventChange,
    handleParamUpdate,
    saveParamsAndGenerate,
    handleBlockUpdates,
    scheduleBlockTrigger,
    scheduleExtraBlockUpdate,
    cancelExtraBlockUpdate,
    setSaveOriginals,
    registerFreeBlockFlushHandler,
    registerSlotBlockFlushHandler,
    updatePlanLock,
    updateTableName,
    immediateFlush: immediateFlushAll,
    /** Full generate now; does not flush pending debounce edits (policy A). */
    regeneratePlan: runGeneratorOnce,
    toastAction,
    openPlanPopout,
    focusPlanPopout,
    dockPlanPopout,
  }
}
