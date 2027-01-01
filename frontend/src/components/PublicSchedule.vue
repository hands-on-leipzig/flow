<script setup lang="ts">
import {computed, nextTick, onMounted, onUnmounted, ref, watch} from 'vue'
import {useRoute, useRouter} from 'vue-router'
import axios from 'axios'
import {
  formatBerlinTimeOnly,
  parseBerlinWallTime,
} from '@/utils/dateTimeFormat'
import {programLogoAlt, programLogoSrc} from '@/utils/images'
import {logSurfaceAccess} from '@/utils/usageCapture'
import {sameOriginSrc} from '@/utils/sameOriginSrc'
import EventMap from '@/components/molecules/EventMap.vue'
import {EXPLORE_GROUP_COLOR} from '@/utils/exploreGroups'
import DayAppQrPanel from '@/components/molecules/DayAppQrPanel.vue'
import Spinner from '@/components/atoms/Spinner.vue'
import ProgramOfficialName from '@/components/atoms/ProgramOfficialName.vue'

const PRINT_FIT_AUDIENCE_ROLE_IDS = [6, 10, 14, 24] as const
const PRINT_FIT_HOT_ORANGE = '#F78B1F'

const props = defineProps<{
  planId: number | string
  embedded?: boolean
  printFit?: boolean
}>()

const emit = defineEmits<{
  exit: []
  printChrome: [chrome: PrintScheduleChrome]
}>()

type RoomHint = {
  name: string
  navigation: string | null
  accessible: boolean
}

type RoleOption = {
  value: number | null
  label: string
  parameter: string | null
  noshow: boolean
  organization?: string | null
  location?: string | null
  room?: RoomHint | null
  section?: string | null
}

type VisitorProgram = {
  id: number
  display_name: string
  official_name?: string | null
  sequence: number
  logo_stem?: string | null
  logo_white?: string | null
  color_hex: string
}

type EventLogo = {
  id: number
  title?: string | null
  link?: string | null
  url: string
}

export type PrintScheduleChrome = {
  eventName: string
  subject: string
  subjectLogoSrc: string | null
  subjectLogoAlt: string
  barColor: string
  onlinePlanQr: string | null
  wifiQr: string | null
  eventLogos: EventLogo[]
  rolesReady: boolean
  calendarReady: boolean
}

type Role = {
  id: number
  name: string
  first_program: number | null
  first_program_name?: string | null
  first_program_sequence?: number | null
  first_program_display_name?: string | null
  first_program_official_name?: string | null
  color_hex: string
  logo_stem?: string | null
  logo_white: string
  differentiation_parameter: string | null
  group_label?: string | null
  options: RoleOption[]
}

type EntityKind = 'team' | 'lane' | 'table'

type EntityMeeting = {
  start_time: string
  team: number
  label: string
  volunteer?: boolean
}

type OpenPlace = {
  program: number
  round: number
  check_start: string | null
  start: string
  end: string
  table: number
  table_label: string
  opponent: number
  opponent_label: string
  /** Check (or alliance talk) and match in the format of the schedule; the plan of a team does not carry them. */
  group: Group | null
}

/** Shown at the empty place of a match while the volunteer team is not released (the server marks the place). */
const EMPTY_PLACE_LABEL = 'Freiwilliges Team ohne Wertung'

type Activity = {
  activity_id: number
  start_time: string
  end_time: string
  activity_name: string
  activity_type_code?: string | null
  team: number | null
  team_name: string | null
  jury_team_noshow?: boolean
  table_1: number | null
  table_1_team: number | null
  table_1_team_name: string | null
  table_1_volunteer?: boolean
  table_1_empty?: boolean
  table_2: number | null
  table_2_team: number | null
  table_2_team_name: string | null
  table_2_volunteer?: boolean
  table_2_empty?: boolean
  lane: number | null
  table_1_name: string | null
  table_2_name: string | null
  meta: {
    first_program_id: number | null
    description: string | null
    link?: string | null
  }
  room: {
    room_name: string | null
    room_type_name: string | null
    navigation?: string | null
    accessible?: boolean | null
  }
}

type Group = {
  activity_group_id: number
  group_meta: {
    name: string | null
    first_program_id: number | null
    description: string | null
    link?: string | null
    activity_type_code?: string | null
    /** punctual | window | info — from m_activity_type_detail.presence */
    presence?: 'punctual' | 'window' | 'info' | string | null
  }
  start_time: string | null
  end_time: string | null
  activities: Activity[]
}

type TimedGroup = {
  group: Group
  startMs: number
  endMs: number
  durationMin: number
  current: boolean
  past: boolean
  parallel: boolean
  rooms: RoomHint[]
}

type CalBlock = TimedGroup & {
  top: number
  height: number
  /** Spalte 0…n-1 bei parallelen Karten */
  overlapCol: number
  /** Anzahl Spalten im Overlap-Cluster */
  overlapCols: number
  /** Langer Hintergrund-Block (Mittagessen etc.) mit Titel in der freien Mitte */
  isBand: boolean
  /** Titel-Position innerhalb des Bands (0–100%), Mitte der größten Lücke */
  labelTopPct: number
  /** Pixelhöhe der freien Lücke, in die das Band-Label passen muss */
  labelGapPx: number
}

/** Echter 1:1-Maßstab: 2px pro Minute = 120px pro Stunde */
const PX_PER_MINUTE = 2
const GUTTER = 52
/** Pixel budget so a row is omitted instead of cut by overflow. */
const BLOCK_BORDER_Y = 2
const BLOCK_PAD_Y = 8
const BLOCK_CHROME_Y = BLOCK_BORDER_Y + BLOCK_PAD_Y
const BLOCK_ROW_GAP = 1
const BLOCK_TITLE_LINE = 14
const BLOCK_META_LINE = 14
const BLOCK_ROOM_LINE = 14
/** Band type stays 0.95rem / 0.72rem. These match that size, not the card budget. */
const BAND_TITLE_LINE = 19
const BAND_META_LINE = 14
const BAND_ROW_GAP = 3
const notAccessibleIcon = '/flow/accessible_no.png'
const printTimelineEl = ref<HTMLElement | null>(null)
const printStageHeightPx = ref(0)
let printStageObserver: ResizeObserver | null = null

function groupPresence(group: Group): 'punctual' | 'window' | 'info' {
  const p = group.group_meta?.presence
  if (p === 'window' || p === 'info' || p === 'punctual') return p
  return 'punctual'
}

/** Hintergrundspur aus Stammdaten-presence (window/info), nicht mehr nur Dauer */
function isBackgroundBand(group: Group): boolean {
  const presence = groupPresence(group)
  if (presence === 'window' || presence === 'info') return true
  return false
}

const route = useRoute()
const router = useRouter()

const loadingRoles = ref(true)
const loadingSchedule = ref(false)
const error = ref<string | null>(null)
const eventName = ref('')
const eventId = ref<number | null>(null)
const eventSlug = ref<string | null>(null)
const checkInEnabled = ref(false)
const cockpitEnabled = ref(false)
/** The server decides: guests get the schedule once it is published, organisers always. */
const unpublished = ref(false)

function isNotPublished(e: any): boolean {
  return e?.response?.status === 403 && e.response.data?.code === 'not_published'
}

/** The PDF service has no login; the id of its print job opens the schedule instead. */
const printJobParams = computed<Record<string, string>>(() => {
  const job = route.query.print
  return props.printFit && typeof job === 'string' && job ? {print: job} : {}
})
const roles = ref<Role[]>([])
const programs = ref<VisitorProgram[]>([])
const publicLink = ref<string | null>(null)
const guestWifi = ref<{ssid: string; password: string; instruction: string; qrcode: string} | null>(null)
const qrOpen = ref(false)
const practiceRooms = ref<Record<string, {label: string; rooms: RoomHint[]}>>({})
const eventLogos = ref<EventLogo[]>([])
const printQrcode = ref<string | null>(null)
const printWifiQrcode = ref<string | null>(null)
const groups = ref<Group[]>([])
const nowMs = ref(Date.now())
const roleFilter = ref('')
const selectedBlockId = ref<number | null>(null)

const selectedRole = ref<number | null>(null)
const selectedTeam = ref<number | null>(null)
const selectedLane = ref<number | null>(null)
const selectedTable = ref<number | null>(null)
const includeExpired = ref(false)
const filterOpen = ref(false)
const roleSheetOpen = ref(false)
const pickerLevel = ref<1 | 2 | 3>(1)
const pickerProgramKey = ref<number | 'allgemein' | null>(null)
const pickerRole = ref<Role | null>(null)
const entityInfo = ref<{
  kind: EntityKind
  value: number
  firstProgram: number | null
  activityTypeCode?: string | null
} | null>(null)
const entityMeetings = ref<EntityMeeting[]>([])
let entityMeetingsSeq = 0

let nowTimer: ReturnType<typeof setInterval> | null = null
/** Which teleported sheet owns the shared swipe-dismiss gesture */
const activeSheet = ref<'detail' | 'role'>('detail')

const numericPlanId = computed(() => Number(props.planId))
const hasRoleSelection = computed(() => selectedRole.value != null)
const planReady = computed(() => !loadingRoles.value && !error.value && !unpublished.value)
const printFitReady = computed(() => {
  if (loadingRoles.value || loadingSchedule.value) return false
  if (error.value) return true
  if (!timedGroups.value.length) return true
  return printStageHeightPx.value > 0
})

const routeSlug = computed(() => {
  const slug = route.params.slug
  return typeof slug === 'string' && slug !== '' ? slug : null
})

const effectiveSlug = computed(() => routeSlug.value || eventSlug.value)

const checkInPath = computed(() => {
  const slug = effectiveSlug.value
  return slug ? `/${slug}/check-in` : null
})

const cockpitPath = computed(() => {
  const slug = effectiveSlug.value
  return slug ? `/${slug}/cockpit` : null
})

const showCheckInLink = computed(() => checkInEnabled.value && !!checkInPath.value)
const showCockpitLink = computed(() => cockpitEnabled.value && !!cockpitPath.value)

const canLeaveToPublicPage = computed(() => props.embedded || !!effectiveSlug.value)

function leaveToPublicPage() {
  if (props.embedded) {
    emit('exit')
    return
  }
  const slug = effectiveSlug.value
  if (slug) void router.push(`/${slug}`)
}

const selectedRoleMeta = computed(() =>
    roles.value.find((r) => r.id === selectedRole.value) || null
)

const roleAccent = computed(() => {
  const hex = selectedRoleMeta.value?.color_hex
  return hex ? `#${hex}` : '#ea580c'
})

const printFitJoint = computed(() => props.printFit && selectedRole.value === 14)

const printFitSubjectProgram = computed(() => {
  if (!props.printFit || printFitJoint.value) return null
  const id = selectedRoleMeta.value?.first_program
  if (id == null) return null
  return programs.value.find((program) => program.id === id) ?? null
})

/** " – Freitag, 9. April" on the sheet of one day of a multi-day event, else nothing. */
const printFitDayLabel = computed(() => {
  if (!props.printFit || selectedDay.value == null) return ''
  const tab = dayTabs.value.find((item) => item.key === selectedDay.value)
  return tab ? ` – ${tab.weekday}, ${tab.date}` : ''
})

const printFitSubject = computed(() => {
  if (!props.printFit) return ''
  if (printFitJoint.value) return `Publikum${printFitDayLabel.value}`
  return printFitSubjectProgram.value?.official_name
    || printFitSubjectProgram.value?.display_name
    || selectedRoleMeta.value?.first_program_official_name
    || selectedRoleMeta.value?.first_program_display_name
    || 'Publikum'
})

const printFitBarColor = computed(() => {
  if (!props.printFit) return roleAccent.value
  if (printFitJoint.value) return PRINT_FIT_HOT_ORANGE
  const hex = printFitSubjectProgram.value?.color_hex || selectedRoleMeta.value?.color_hex
  if (!hex) return PRINT_FIT_HOT_ORANGE
  return hex.startsWith('#') ? hex : `#${hex}`
})

function qrDataUrl(raw: string | null): string | null {
  if (!raw) return null
  const value = raw.trim()
  if (value === '') return null
  if (value.startsWith('data:')) return value
  return `data:image/png;base64,${value}`
}

const printOnlinePlanQr = computed(() => qrDataUrl(printQrcode.value))
const printWifiQr = computed(() => qrDataUrl(printWifiQrcode.value))

const printChromePayload = computed((): PrintScheduleChrome => ({
  eventName: eventName.value,
  subject: printFitSubject.value || '',
  subjectLogoSrc: printFitSubjectProgram.value
      ? programLogoSrc(printFitSubjectProgram.value, 'v')
      : null,
  subjectLogoAlt: printFitSubjectProgram.value
      ? programLogoAlt(printFitSubjectProgram.value)
      : '',
  barColor: printFitBarColor.value,
  onlinePlanQr: printOnlinePlanQr.value,
  wifiQr: printWifiQr.value,
  eventLogos: eventLogos.value,
  rolesReady: !loadingRoles.value,
  calendarReady: printFitReady.value,
}))

const ALLGEMEIN_LOGO = {logo_white: 'FLL_column_heading.png'}

const attachedCount = computed(() => programs.value.length)

const pickerRoles = computed(() => {
  if (attachedCount.value === 1) {
    return roles.value.filter((r) => r.first_program != null)
  }
  return roles.value
})

const programRows = computed(() =>
    programs.value.filter((program) =>
        pickerRoles.value.some((role) => role.first_program === program.id),
    ),
)

const showAllgemein = computed(() =>
    attachedCount.value >= 2
    && pickerRoles.value.some((role) => role.first_program == null),
)

const showProgramLevel = computed(() =>
    programRows.value.length + (showAllgemein.value ? 1 : 0) >= 2,
)

const pickerLevel2Roles = computed(() => {
  if (pickerProgramKey.value === 'allgemein') {
    return pickerRoles.value.filter((role) => role.first_program == null)
  }
  if (pickerProgramKey.value == null) return []
  return pickerRoles.value.filter((role) => role.first_program === pickerProgramKey.value)
})

function roleNeedsPicker(role: Role): boolean {
  return !(role.options.length === 1 && role.options[0].value == null)
}

function roleAccentHex(role: Role): string {
  return role.color_hex ? `#${role.color_hex}` : '#6b7280'
}

const selectionLabel = computed(() => {
  const role = selectedRoleMeta.value
  if (!role) return ''
  const param = role.differentiation_parameter
  let value: number | null = null
  if (param === 'team') value = selectedTeam.value
  if (param === 'lane') value = selectedLane.value
  if (param === 'table') value = selectedTable.value
  if (value == null) return role.name
  const option = role.options.find((o) => o.value === value)
  return option ? `${role.name}: ${option.label}` : `${role.name} ${value}`
})

const entityPageLabel = computed(() => {
  if (!entityInfo.value) return ''
  const role = entityInfoRole.value
  const title = entityInfoTitle.value
  if (role && title) return `${role.name}: ${title}`
  return title
})

const roleChipLabel = computed(() => selectionLabel.value || 'Überblick')

const pageTitle = computed(() => {
  const label = entityPageLabel.value || selectionLabel.value
  if (label) return `${label} · ${eventName.value || 'Online-Zeitplan'}`
  if (eventName.value) return `Überblick · ${eventName.value}`
  return 'Überblick'
})

function timeLabel(value: string | null | undefined) {
  return formatBerlinTimeOnly(value)
}

function clockLabel(ms: number = nowMs.value) {
  return formatBerlinTimeOnly(ms)
}

function programLogo(program: Parameters<typeof programLogoSrc>[0]) {
  return programLogoSrc(program)
}

function durationLabel(minutes: number): string {
  if (minutes < 60) return `${minutes} Min`
  const h = Math.floor(minutes / 60)
  const m = minutes % 60
  return m ? `${h} Std ${m} Min` : `${h} Std`
}

function berlinPartsOf(ms: number) {
  const s = new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Europe/Berlin',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    hourCycle: 'h23',
  }).formatToParts(new Date(ms))
  const map: Record<string, string> = {}
  for (const p of s) if (p.type !== 'literal') map[p.type] = p.value
  return map
}

function floorToHour(ms: number): number {
  const p = berlinPartsOf(ms)
  return parseBerlinWallTime(`${p.year}-${p.month}-${p.day} ${p.hour}:00:00`) ?? ms
}

function ceilToHour(ms: number): number {
  const p = berlinPartsOf(ms)
  const floored = parseBerlinWallTime(`${p.year}-${p.month}-${p.day} ${p.hour}:00:00`) ?? ms
  if (Number(p.minute) === 0 && Number(p.second) === 0) return floored
  return floored + 60 * 60 * 1000
}

function formatHourMark(ms: number): string {
  return formatBerlinTimeOnly(ms)
}

function normalizeLabel(value: string | null | undefined): string {
  return (value || '').trim().toLowerCase().replace(/\s+/g, ' ')
}

/** „Eröffnung C“ ≈ „Eröffnung Challenge“ — kein zweiter Titel nötig */
function namesRedundant(a: string | null | undefined, b: string | null | undefined): boolean {
  const x = normalizeLabel(a)
  const y = normalizeLabel(b)
  if (!x || !y) return !x && !y
  if (x === y) return true
  if (x.startsWith(y) || y.startsWith(x)) return true
  let i = 0
  while (i < x.length && i < y.length && x[i] === y[i]) i++
  return i >= 8
}

function activityHasLinks(activity: Activity): boolean {
  return !!(
      activity.team
      || activity.table_1
      || activity.table_1_team
      || activity.table_2
      || activity.table_2_team
      || activity.lane
  )
}

/** Teams on stage: one activity per presentation, everybody else watches. */
const STAGE_CODES = ['c_presentations', 'f8_presentations']

function isStagePresentation(activity: Activity): boolean {
  return STAGE_CODES.includes(activity.activity_type_code ?? '')
}

/** The presentation of the team whose schedule is shown. */
function isOwnPresentation(activity: Activity): boolean {
  return isStagePresentation(activity)
      && selectedTeam.value != null
      && activity.team === selectedTeam.value
      && selectedRoleMeta.value?.first_program === activity.meta?.first_program_id
}

function ownPresentationStart(group: Group): string | null {
  return (group.activities || []).find(isOwnPresentation)?.start_time ?? null
}

type ActivityLinkRow = {
  place: {kind: 'table' | 'lane', value: number, label: string} | null
  team: {value: number, label: string, noshow?: boolean, volunteer?: boolean, empty?: boolean} | null
}

function activityLinkRows(activity: Activity): ActivityLinkRow[] {
  const program = activity.meta?.first_program_id
  const typeCode = activity.activity_type_code
  const team = (
      value: number | null | undefined,
      label: string | null | undefined,
      volunteer = false,
      empty = false,
  ) => {
    if (empty) return {value: 0, label: EMPTY_PLACE_LABEL, volunteer: true, empty: true}
    return value && label ? (volunteer ? {value, label, volunteer: true} : {value, label}) : null
  }
  const rows: ActivityLinkRow[] = []

  for (const [table, tableTeam, tableTeamName, volunteer, empty] of [
    [activity.table_1, activity.table_1_team, activity.table_1_team_name, activity.table_1_volunteer, activity.table_1_empty],
    [activity.table_2, activity.table_2_team, activity.table_2_team_name, activity.table_2_volunteer, activity.table_2_empty],
  ] as const) {
    if (!table && !tableTeam) continue
    rows.push({
      place: table
          ? {kind: 'table', value: table, label: sliceOptionLabel('table', table, program, typeCode)}
          : null,
      team: team(tableTeam, tableTeamName, !!volunteer, !!empty),
    })
  }

  const ownTeam = team(activity.team, activity.team_name)
  if (ownTeam && isStagePresentation(activity)) ownTeam.noshow = activity.jury_team_noshow
  if (activity.lane) {
    rows.push({
      place: {kind: 'lane', value: activity.lane, label: sliceOptionLabel('lane', activity.lane, program)},
      team: ownTeam,
    })
  } else if (ownTeam) {
    rows.push({place: null, team: ownTeam})
  }

  return rows.filter((row) => row.place || row.team)
}

function activityAddsDetail(group: Group, activity: Activity): boolean {
  if (activityHasLinks(activity)) return true

  if (!namesRedundant(activity.activity_name, group.group_meta?.name)) return true

  const aStart = parseBerlinWallTime(activity.start_time)
  const aEnd = parseBerlinWallTime(activity.end_time)
  const gStart = parseBerlinWallTime(group.start_time)
  const gEnd = parseBerlinWallTime(group.end_time)
  if (aStart != null && gStart != null && Math.abs(aStart - gStart) > 60_000) return true
  if (aEnd != null && gEnd != null && Math.abs(aEnd - gEnd) > 60_000) return true

  const aRoom = roomHintFromActivity(activity)?.name
  const gRoom = primaryRoomHint(group)?.name
  if (aRoom && gRoom && !namesRedundant(aRoom, gRoom) && !namesRedundant(aRoom, group.group_meta?.name)) {
    return true
  }
  return false
}

function roomHintFromActivity(activity: Activity): RoomHint | null {
  const physical = (activity.room?.room_name || '').trim()
  const typeName = (activity.room?.room_type_name || '').trim()
  const name = physical || typeName
  if (!name) return null
  if (!physical) {
    return {name, navigation: null, accessible: true}
  }
  const navigation = (activity.room?.navigation || '').trim() || null
  return {
    name,
    navigation,
    accessible: activity.room?.accessible !== false,
  }
}

function roomHintFromOption(option: RoleOption | null | undefined): RoomHint | null {
  const name = (option?.room?.name || '').trim()
  if (!name) return null
  return {
    name,
    navigation: (option.room?.navigation || '').trim() || null,
    accessible: option.room?.accessible !== false,
  }
}

function roomForTable(table: number, firstProgram: number | null): RoomHint | null {
  for (const group of groups.value) {
    for (const activity of group.activities || []) {
      if (activity.table_1 !== table && activity.table_2 !== table) continue
      if (
        firstProgram != null
        && activity.meta?.first_program_id != null
        && activity.meta.first_program_id !== firstProgram
      ) continue
      const room = roomHintFromActivity(activity)
      if (room) return room
    }
  }
  return null
}

function roomForLane(lane: number, firstProgram: number | null): RoomHint | null {
  for (const group of groups.value) {
    for (const activity of group.activities || []) {
      if (activity.lane !== lane) continue
      if (
        firstProgram != null
        && activity.meta?.first_program_id != null
        && activity.meta.first_program_id !== firstProgram
      ) continue
      const room = roomHintFromActivity(activity)
      if (room) return room
    }
  }
  return null
}

function primaryRoomHint(group: Group): RoomHint | null {
  for (const activity of group.activities) {
    const room = roomHintFromActivity(activity)
    if (room) return room
  }
  return null
}

/** Distinct rooms in activity order. A name that is already the group title is omitted. */
function displayRooms(group: Group): RoomHint[] {
  const seen = new Set<string>()
  const rooms: RoomHint[] = []
  const title = group.group_meta?.name
  for (const activity of group.activities) {
    const room = roomHintFromActivity(activity)
    if (!room || namesRedundant(room.name, title) || seen.has(room.name)) continue
    seen.add(room.name)
    rooms.push(room)
  }
  return rooms
}

function roomListLabel(rooms: RoomHint[]): string {
  return rooms.map((room) => room.name).join(', ')
}

/**
 * Activities nur zeigen, wenn sie Mehrwert haben (Teams, andere Zeiten, mehrere sinnvolle Einträge).
 * Sonst reicht die Gruppe (+ Beschreibung).
 */
function detailActivities(group: Group): Activity[] {
  // On stage only presentations with a team say more than the block itself.
  const acts = (group.activities || []).filter((a) => !isStagePresentation(a) || a.team_name)
  if (acts.length === 0) return []

  const useful = acts.filter((a) => activityAddsDetail(group, a))
  if (useful.length > 0) return useful

  // Mehrere Activities mit unterschiedlichen Zeiten → zeigen
  if (acts.length > 1) {
    const keys = new Set(acts.map((a) => `${a.start_time}|${a.end_time}`))
    if (keys.size > 1) return acts
  }
  return []
}

function hasExpandableDetail(group: Group): boolean {
  return detailActivities(group).length > 0
}

function groupInfoLink(group: Group): string | null {
  if (group.group_meta?.link) return group.group_meta.link
  const links = new Set((group.activities || []).map((a) => a.meta?.link).filter((l): l is string => !!l))
  return links.size === 1 ? [...links][0] : null
}

type DetailTimeBlock = {
  key: string
  start: string
  end: string | null
  activities: Activity[]
}

function detailTimeBlocks(group: Group): DetailTimeBlock[] {
  const blocks: DetailTimeBlock[] = []
  const byKey = new Map<string, DetailTimeBlock>()
  for (const activity of detailActivities(group)) {
    const key = `${activity.start_time}|${activity.end_time ?? ''}`
    let block = byKey.get(key)
    if (!block) {
      block = {key, start: activity.start_time, end: activity.end_time ?? null, activities: []}
      byKey.set(key, block)
      blocks.push(block)
    }
    block.activities.push(activity)
  }
  return blocks
}

/** `each`: names differ per row; `once`: shared name worth one caption; `none`: repeats the group title. */
function detailNameMode(group: Group): 'each' | 'once' | 'none' {
  const acts = detailActivities(group)
  const names = new Set(acts.map((a) => normalizeLabel(a.activity_name)))
  if (names.size > 1) return 'each'
  if (namesRedundant(acts[0]?.activity_name, group.group_meta?.name)) return 'none'
  return acts.length > 1 ? 'once' : 'each'
}

/** Alle geparsten Gruppen (ohne Filter), sortiert */
const parsedGroups = computed(() => {
  return groups.value
      .map((group) => {
        const startMs = parseBerlinWallTime(group.start_time)
        const endMs = parseBerlinWallTime(group.end_time)
        if (startMs == null || endMs == null || endMs <= startMs) return null
        const durationMin = Math.max(1, Math.round((endMs - startMs) / 60000))
        return {
          group,
          startMs,
          endMs,
          durationMin,
          rooms: displayRooms(group),
        }
      })
      .filter((g): g is NonNullable<typeof g> => g != null)
      .sort((a, b) => a.startMs - b.startMs || a.endMs - b.endMs)
})

/** Berlin calendar day of an instant, "YYYY-MM-DD". */
function berlinDayKey(ms: number): string {
  return new Intl.DateTimeFormat('en-CA', {timeZone: 'Europe/Berlin'}).format(new Date(ms))
}

/** The days of a multi-day event (finale) in order; empty for one-day events. */
const eventDays = computed((): string[] => {
  const keys = [...new Set(parsedGroups.value.map((item) => berlinDayKey(item.startMs)))].sort()
  return keys.length > 1 ? keys : []
})

const selectedDay = ref<string | null>(null)

/** Before the event and on day 1: day 1. From day 2 on: the latest day that has begun. */
function defaultEventDay(days: string[]): string {
  const today = berlinDayKey(Date.now())
  const begun = days.filter((day) => day <= today)
  return begun.length ? begun[begun.length - 1] : days[0]
}

/** Print view: the day asked for with ?day=YYYY-MM-DD (one sheet per day); without it all days. */
function printFitDay(days: string[]): string | null {
  const raw = route.query.day
  const value = Array.isArray(raw) ? raw[0] : raw
  return typeof value === 'string' && days.includes(value) ? value : null
}

watch(eventDays, (days) => {
  if (!days.length) {
    selectedDay.value = null
  } else if (props.printFit) {
    selectedDay.value = printFitDay(days)
  } else if (selectedDay.value == null || !days.includes(selectedDay.value)) {
    selectedDay.value = defaultEventDay(days)
  }
}, {immediate: true})

const dayTabs = computed(() => eventDays.value.map((day) => {
  const ms = parseBerlinWallTime(`${day} 12:00:00`) ?? Date.now()
  const part = (options: Intl.DateTimeFormatOptions) =>
      new Intl.DateTimeFormat('de-DE', {timeZone: 'Europe/Berlin', ...options}).format(new Date(ms))
  return {
    key: day,
    weekday: part({weekday: 'long'}),
    date: part({day: 'numeric', month: 'long'}),
  }
}))

/** The groups of the chosen day; all of them for one-day events. */
const dayGroups = computed(() => {
  if (!eventDays.value.length || selectedDay.value == null) return parsedGroups.value
  return parsedGroups.value.filter((item) => berlinDayKey(item.startMs) === selectedDay.value)
})

async function selectDay(day: string) {
  if (day === selectedDay.value) return
  selectedDay.value = day
  selectedOpenPlace.value = null
  selectedBlockId.value = null
  await scrollToNow()
}

/**
 * „Jetzt“ mit echtem Datum: vor dem Event ist alles kommend, danach alles vergangen.
 */
const scheduleNowMs = computed(() => nowMs.value)

const timedGroups = computed((): TimedGroup[] => {
  const now = scheduleNowMs.value
  let sorted = dayGroups.value.map((item) => ({
    ...item,
    current: !props.printFit && item.startMs <= now && now <= item.endMs,
    past: !props.printFit && item.endMs < now,
    parallel: false,
  }))

  if (!includeExpired.value) {
    sorted = sorted.filter((item) => item.endMs >= now)
  }

  let openEnd = -Infinity
  return sorted.map((item) => {
    const parallel = item.startMs < openEnd
    openEnd = Math.max(openEnd, item.endMs)
    return {...item, parallel}
  })
})

const hiddenPastCount = computed(() => {
  if (includeExpired.value || props.printFit) return 0
  const now = scheduleNowMs.value
  return dayGroups.value.filter((item) => item.endMs < now).length
})

/**
 * Print view of one day of a multi-day event: every day sheet gets the hour range of all days
 * (earliest start, latest end), so the sheets hang side by side with the same time scale.
 */
function printFitSharedRange(): {start: number, end: number} | null {
  if (!props.printFit || selectedDay.value == null || eventDays.value.length < 2) return null
  const midnight = (day: string) => parseBerlinWallTime(`${day} 00:00:00`)
  let from = Infinity
  let to = -Infinity
  for (const day of eventDays.value) {
    const base = midnight(day)
    if (base == null) return null
    for (const item of parsedGroups.value) {
      if (berlinDayKey(item.startMs) !== day) continue
      from = Math.min(from, item.startMs - base)
      to = Math.max(to, item.endMs - base)
    }
  }
  const base = midnight(selectedDay.value)
  if (base == null || !Number.isFinite(from) || !Number.isFinite(to)) return null
  const start = floorToHour(base + from)
  const end = ceilToHour(base + to)
  return end > start ? {start, end} : null
}

const dayRange = computed(() => {
  if (!timedGroups.value.length) return null
  const shared = printFitSharedRange()
  if (shared) return shared
  const first = timedGroups.value[0].startMs
  const last = timedGroups.value.reduce((max, g) => Math.max(max, g.endMs), first)
  let start = floorToHour(first)
  let end = ceilToHour(last)
  if (!props.printFit) {
    const now = scheduleNowMs.value
    // Raster soll „Jetzt“ enthalten, wenn es im Tag liegt
    if (now >= first - 60 * 60 * 1000 && now <= last + 60 * 60 * 1000) {
      if (now < start) start = floorToHour(now)
      if (now > end) end = ceilToHour(now)
    }
  }
  if (end <= start) end = start + 60 * 60 * 1000
  return {start, end}
})

const pxPerMinute = computed(() => {
  if (!props.printFit) return PX_PER_MINUTE
  const range = dayRange.value
  const height = printStageHeightPx.value
  if (!range || height <= 0) return PX_PER_MINUTE
  const durationMinutes = (range.end - range.start) / 60000
  if (durationMinutes <= 0) return PX_PER_MINUTE
  return height / durationMinutes
})

const timelineHeight = computed(() => {
  if (!dayRange.value) return 0
  return ((dayRange.value.end - dayRange.value.start) / 60000) * pxPerMinute.value
})

const hourMarks = computed(() => {
  if (!dayRange.value) return [] as number[]
  const marks: number[] = []
  for (let t = dayRange.value.start; t <= dayRange.value.end; t += 60 * 60 * 1000) {
    marks.push(t)
  }
  return marks
})

function largestFreeGap(
    bandStart: number,
    bandEnd: number,
    blockers: {startMs: number; endMs: number}[]
): {centerPct: number; heightMs: number; spansBand: boolean} {
  const span = bandEnd - bandStart
  if (span <= 0) return {centerPct: 50, heightMs: 0, spansBand: true}

  const clipped = blockers
      .map((b) => ({
        start: Math.max(bandStart, b.startMs),
        end: Math.min(bandEnd, b.endMs),
      }))
      .filter((b) => b.end > b.start)
      .sort((a, b) => a.start - b.start)

  const merged: {start: number; end: number}[] = []
  for (const b of clipped) {
    const last = merged[merged.length - 1]
    if (!last || b.start > last.end) merged.push({...b})
    else last.end = Math.max(last.end, b.end)
  }

  type Gap = {start: number; end: number}
  const gaps: Gap[] = []
  let cursor = bandStart
  for (const m of merged) {
    if (m.start > cursor) gaps.push({start: cursor, end: m.start})
    cursor = Math.max(cursor, m.end)
  }
  if (cursor < bandEnd) gaps.push({start: cursor, end: bandEnd})

  if (!gaps.length) return {centerPct: 50, heightMs: 0, spansBand: false}
  const best = gaps.reduce((a, b) => (b.end - b.start > a.end - a.start ? b : a))
  const center = (best.start + best.end) / 2
  return {
    centerPct: ((center - bandStart) / span) * 100,
    heightMs: best.end - best.start,
    spansBand: best.start <= bandStart && best.end >= bandEnd,
  }
}

/**
 * Kalender-Spalten für parallele (nicht-Band) Events:
 * Cluster überlappender Karten → greedy Spalten → volle Cluster-Breite teilen.
 */
function assignOverlapColumns(
    cards: {id: number; startMs: number; endMs: number}[]
): Map<number, {col: number; cols: number}> {
  const sorted = [...cards].sort((a, b) => a.startMs - b.startMs || a.endMs - b.endMs)
  const result = new Map<number, {col: number; cols: number}>()

  let i = 0
  while (i < sorted.length) {
    const cluster = [sorted[i]]
    let clusterEnd = sorted[i].endMs
    let j = i + 1
    while (j < sorted.length && sorted[j].startMs < clusterEnd) {
      cluster.push(sorted[j])
      clusterEnd = Math.max(clusterEnd, sorted[j].endMs)
      j++
    }

    const colEndTimes: number[] = []
    for (const ev of cluster) {
      let col = 0
      while (col < colEndTimes.length && colEndTimes[col] > ev.startMs) col++
      if (col === colEndTimes.length) colEndTimes.push(ev.endMs)
      else colEndTimes[col] = ev.endMs
      result.set(ev.id, {col, cols: 0})
    }
    const cols = Math.max(1, colEndTimes.length)
    for (const ev of cluster) {
      const layout = result.get(ev.id)
      if (layout) layout.cols = cols
    }
    i = j
  }
  return result
}

const calendarBlocks = computed((): CalBlock[] => {
  if (!dayRange.value) return []
  const base = dayRange.value.start
  const items = timedGroups.value

  // Stammdaten-presence: window/info → Hintergrundspur; punctual → Karte
  const bandIds = new Set(
      items.filter((i) => isBackgroundBand(i.group)).map((i) => i.group.activity_group_id)
  )

  const cardLayouts = assignOverlapColumns(
      items
          .filter((i) => !bandIds.has(i.group.activity_group_id))
          .map((i) => ({
            id: i.group.activity_group_id,
            startMs: i.startMs,
            endMs: i.endMs,
          }))
  )

  return items.map((item) => {
    const isBand = bandIds.has(item.group.activity_group_id)
    const layout = cardLayouts.get(item.group.activity_group_id)

    const blockers = isBand
        ? items.filter(
            (other) =>
                other.group.activity_group_id !== item.group.activity_group_id &&
                !bandIds.has(other.group.activity_group_id) &&
                other.startMs < item.endMs &&
                other.endMs > item.startMs
        )
        : []

    const height = Math.max(((item.endMs - item.startMs) / 60000) * pxPerMinute.value, 2)
    const gap = isBand ? largestFreeGap(item.startMs, item.endMs, blockers) : null
    const labelGapPx = !gap
        ? 0
        : gap.spansBand
            ? Math.max(0, height - BLOCK_BORDER_Y)
            : (gap.heightMs / 60000) * pxPerMinute.value

    return {
      ...item,
      top: ((item.startMs - base) / 60000) * pxPerMinute.value,
      height,
      overlapCol: layout?.col ?? 0,
      overlapCols: layout?.cols ?? 1,
      isBand,
      labelTopPct: gap?.centerPct ?? 50,
      labelGapPx,
    }
  })
})

const nowTop = computed(() => {
  if (!dayRange.value) return null
  const now = scheduleNowMs.value
  if (now < dayRange.value.start || now > dayRange.value.end) return null
  return ((now - dayRange.value.start) / 60000) * pxPerMinute.value
})

// A "volunteers wanted" place opened from the line above the calendar: shown in the same detail as a card.
const selectedOpenPlace = ref<OpenPlace | null>(null)

const selectedOpenPlaceItem = computed((): TimedGroup | null => {
  const group = selectedOpenPlace.value?.group
  if (!group) return null
  const startMs = parseBerlinWallTime(group.start_time)
  const endMs = parseBerlinWallTime(group.end_time)
  if (startMs == null || endMs == null || endMs <= startMs) return null
  const now = scheduleNowMs.value
  return {
    group,
    startMs,
    endMs,
    durationMin: Math.max(1, Math.round((endMs - startMs) / 60000)),
    current: startMs <= now && now <= endMs,
    past: endMs < now,
    parallel: false,
    rooms: displayRooms(group),
  }
})

const selectedItem = computed(() =>
    timedGroups.value.find((g) => g.group.activity_group_id === selectedBlockId.value)
    || selectedOpenPlaceItem.value
    || null
)

const MISSING_PROGRAM_ACCENT = '#888888'

function cssHex(hex: string | null | undefined, fallback = MISSING_PROGRAM_ACCENT): string {
  if (!hex) return fallback
  return hex.startsWith('#') ? hex : `#${hex}`
}

/** Real catalog program. Joint (0) and missing have no program color. */
function programIdOf(id: number | null | undefined): number | null {
  if (id == null || id === 0) return null
  return id
}

function activityProgramId(group: Group): number | null {
  for (const activity of group.activities) {
    const id = programIdOf(activity.meta?.first_program_id)
    if (id != null) return id
  }
  return programIdOf(group.group_meta?.first_program_id)
}

function blockAccent(block: {group: Group}): string {
  const id = activityProgramId(block.group)
  if (id == null) return MISSING_PROGRAM_ACCENT
  const program = programs.value.find((row) => row.id === id)
  return cssHex(program?.color_hex)
}

const timelineWidth = ref(0)

type BlockRows = {
  title: boolean
  titleLines: 1 | 2
  time: boolean
  duration: boolean
  room: boolean
  tight: boolean
}

function durationFitsBesideTime(block: CalBlock): boolean {
  const time = `${timeLabel(block.group.start_time)}–${timeLabel(block.group.end_time)}`
  const duration = durationLabel(block.durationMin)
  const cols = Math.max(1, block.overlapCols)
  const timeline = timelineWidth.value > 0 ? timelineWidth.value : 360
  const track = Math.max(0, timeline - GUTTER - 6)
  const inner = track / cols - 2 - 18
  return (time.length + duration.length + 1) * 6.6 <= inner
}

/** Title first, then the time row, then the room. A row is included only when it fits whole. */
function blockRows(block: CalBlock): BlockRows {
  const rows: BlockRows = {
    title: false,
    titleLines: 1,
    time: false,
    duration: false,
    room: false,
    tight: false,
  }
  const fitsWithPadding = block.height - BLOCK_CHROME_Y >= BLOCK_TITLE_LINE
  const fitsWithoutPadding = block.height - BLOCK_BORDER_Y >= BLOCK_TITLE_LINE
  rows.tight = !fitsWithPadding && fitsWithoutPadding
  let left = block.height - (rows.tight ? BLOCK_BORDER_Y : BLOCK_CHROME_Y)
  if (left < BLOCK_TITLE_LINE) return rows

  rows.title = true
  left -= BLOCK_TITLE_LINE

  if (left - BLOCK_ROW_GAP >= BLOCK_META_LINE) {
    rows.time = true
    rows.duration = durationFitsBesideTime(block)
    left -= BLOCK_ROW_GAP + BLOCK_META_LINE
  }

  if (block.rooms.length > 0 && left - BLOCK_ROW_GAP >= BLOCK_ROOM_LINE) {
    rows.room = true
    left -= BLOCK_ROW_GAP + BLOCK_ROOM_LINE
  }

  if (left - BLOCK_ROW_GAP >= BLOCK_TITLE_LINE) {
    rows.titleLines = 2
  }

  return rows
}

function bandDurationFits(block: CalBlock): boolean {
  const time = `${timeLabel(block.group.start_time)}–${timeLabel(block.group.end_time)}`
  const duration = durationLabel(block.durationMin)
  const timeline = timelineWidth.value > 0 ? timelineWidth.value : 360
  const inner = Math.max(0, timeline - GUTTER - 6 - 16)
  return (time.length + duration.length + 3) * 7 <= inner
}

/** Same keep-order as a card, measured against the open gap and the band's own line size. */
function bandRows(block: CalBlock): BlockRows {
  const rows: BlockRows = {
    title: false,
    titleLines: 1,
    time: false,
    duration: false,
    room: false,
    tight: false,
  }
  let left = block.labelGapPx
  if (left < BAND_TITLE_LINE) return rows

  rows.title = true
  left -= BAND_TITLE_LINE

  if (left - BAND_ROW_GAP >= BAND_META_LINE) {
    rows.time = true
    rows.duration = bandDurationFits(block)
    left -= BAND_ROW_GAP + BAND_META_LINE
  }

  if (block.rooms.length > 0 && left - BAND_ROW_GAP >= BAND_META_LINE) {
    rows.room = true
    left -= BAND_ROW_GAP + BAND_META_LINE
  }

  if (left - BAND_ROW_GAP >= BAND_TITLE_LINE) {
    rows.titleLines = 2
  }

  return rows
}

function blockStyle(block: CalBlock) {
  const accent = blockAccent(block)
  if (block.isBand) {
    return {
      top: `${block.top}px`,
      height: `${block.height}px`,
      left: `${GUTTER}px`,
      right: '0.35rem',
      zIndex: 2,
      '--accent': accent,
      '--label-top': `${block.labelTopPct}%`,
    }
  }

  // Parallele Karten teilen die Spur nebeneinander (Kalender-Spalten)
  const cols = Math.max(1, block.overlapCols)
  const col = Math.min(block.overlapCol, cols - 1)
  const gap = 2
  const track = `100% - ${GUTTER}px - 0.35rem`
  return {
    top: `${block.top}px`,
    height: `${block.height}px`,
    left: `calc(${GUTTER}px + (${track}) * ${col} / ${cols} + ${col > 0 ? gap / 2 : 0}px)`,
    width: `calc((${track}) / ${cols} - ${gap}px)`,
    right: 'auto',
    zIndex: 5 + col + (block.current ? 2 : 0),
    '--accent': accent,
  }
}

function hourStyle(ms: number) {
  if (!dayRange.value) return {}
  const top = ((ms - dayRange.value.start) / 60000) * pxPerMinute.value
  return {top: `${top}px`}
}

const planScrollEl = ref<HTMLElement | null>(null)
const detailBodyEl = ref<HTMLElement | null>(null)
const roleBodyEl = ref<HTMLElement | null>(null)
const filterRootEl = ref<HTMLElement | null>(null)

/** Swipe-down to dismiss (touch + mouse / DevTools mobile preview) */
const sheetDragY = ref(0)
const sheetDragging = ref(false)
let sheetDragStartY = 0
let sheetPointerId: number | null = null
let sheetDragFromBody = false

const DISMISS_DISTANCE = 110

function resetSheetDrag() {
  sheetDragY.value = 0
  sheetDragging.value = false
  sheetPointerId = null
  sheetDragFromBody = false
}

function selectBlock(block: CalBlock | TimedGroup) {
  if (props.printFit) return
  const id = block.group.activity_group_id
  selectedOpenPlace.value = null
  // Detail öffnet als Sheet — kein Page-Scroll
  selectedBlockId.value = selectedBlockId.value === id ? null : id
  if (selectedBlockId.value != null) {
    roleSheetOpen.value = false
    activeSheet.value = 'detail'
  }
  resetSheetDrag()
}

function openOpenPlace(place: OpenPlace) {
  if (props.printFit || !place.group) return
  selectedBlockId.value = null
  selectedOpenPlace.value = place
  roleSheetOpen.value = false
  activeSheet.value = 'detail'
  resetSheetDrag()
}

function closeDetail() {
  selectedOpenPlace.value = null
  selectedBlockId.value = null
  resetSheetDrag()
}

function closeEntityInfo() {
  entityInfo.value = null
  entityMeetings.value = []
}

function matchingSliceRole(
    kind: EntityKind,
    firstProgramId: number | null | undefined,
    activityTypeCode?: string | null,
): Role | undefined {
  const matches = roles.value.filter(
      (r) => r.first_program === firstProgramId && r.differentiation_parameter === kind,
  )
  if (kind !== 'table' || matches.length <= 1) return matches[0]
  const isCheck = (activityTypeCode || '').toLowerCase().includes('check')
  const checkish = (r: Role) =>
      `${r.group_label || ''} ${r.name}`.toLowerCase().includes('check')
  const checkRole = matches.find(checkish)
  const other = matches.find((r) => r !== checkRole)
  return isCheck ? (checkRole || matches[0]) : (other || matches[0])
}

function sliceOptionLabel(
    kind: EntityKind,
    value: number,
    firstProgramId: number | null | undefined,
    activityTypeCode?: string | null,
): string {
  const role = matchingSliceRole(kind, firstProgramId, activityTypeCode)
  const option = role?.options.find((o) => o.value === value)
  if (option?.label) return option.label
  if (kind === 'team') return 'Team'
  const groupLabel = (role?.group_label || '').trim()
  if (groupLabel) return `${groupLabel} ${value}`
  return String(value)
}

const entityInfoRole = computed(() => {
  if (!entityInfo.value) return undefined
  return matchingSliceRole(
      entityInfo.value.kind,
      entityInfo.value.firstProgram,
      entityInfo.value.activityTypeCode,
  )
})

const entityInfoTitle = computed(() => {
  if (!entityInfo.value) return ''
  return sliceOptionLabel(
      entityInfo.value.kind,
      entityInfo.value.value,
      entityInfo.value.firstProgram,
      entityInfo.value.activityTypeCode,
  )
})

const entityInfoProgram = computed(() => {
  const id = entityInfo.value?.firstProgram
  if (id == null) return null
  return programs.value.find((program) => program.id === id)
      ?? entityInfoRole.value
      ?? null
})

const entityInfoCta = computed(() => `Zeitplan von ${entityInfoTitle.value} anzeigen`)

const entityInfoTeamOption = computed(() => {
  if (!entityInfo.value || entityInfo.value.kind !== 'team') return null
  return entityInfoRole.value?.options.find((option) => option.value === entityInfo.value?.value) ?? null
})

const entityInfoOrganization = computed(() => {
  const value = (entityInfoTeamOption.value?.organization || '').trim()
  return value || null
})

const entityInfoLocation = computed(() => {
  const value = (entityInfoTeamOption.value?.location || '').trim()
  return value || null
})

const entityInfoRoom = computed((): RoomHint | null => {
  if (!entityInfo.value) return null
  if (entityInfo.value.kind === 'team') return roomHintFromOption(entityInfoTeamOption.value)
  if (entityInfo.value.kind === 'table') {
    return roomForTable(entityInfo.value.value, entityInfo.value.firstProgram)
  }
  if (entityInfo.value.kind === 'lane') {
    return roomForLane(entityInfo.value.value, entityInfo.value.firstProgram)
  }
  return null
})

const entityInfoPracticeRooms = computed(() => {
  if (!entityInfo.value || entityInfo.value.kind !== 'team' || entityInfo.value.firstProgram == null) return null
  const entry = practiceRooms.value[String(entityInfo.value.firstProgram)]
  return entry && entry.rooms.length > 0 ? entry : null
})

function resetPickerToTop() {
  roleFilter.value = ''
  pickerRole.value = null
  if (showProgramLevel.value) {
    pickerLevel.value = 1
    pickerProgramKey.value = null
    return
  }
  pickerLevel.value = 2
  pickerProgramKey.value = programRows.value[0]?.id
      ?? (showAllgemein.value ? 'allgemein' : null)
}

function pickerGoBack() {
  roleFilter.value = ''
  if (pickerLevel.value === 3) {
    pickerRole.value = null
    pickerLevel.value = 2
    return
  }
  if (pickerLevel.value === 2 && showProgramLevel.value) {
    pickerProgramKey.value = null
    pickerLevel.value = 1
  }
}

const pickerAtTop = computed(() =>
    showProgramLevel.value ? pickerLevel.value === 1 : pickerLevel.value === 2,
)

const pickerSliceNoun = computed(() => {
  const role = pickerRole.value
  if (!role) return 'Auswahl'
  if (role.differentiation_parameter === 'team') return 'Team'
  const label = (role.group_label || '').trim()
  return label || role.name
})

const pickerLead = computed(() => {
  if (pickerLevel.value === 3 && pickerRole.value) {
    return pickerSliceNoun.value === 'Team' ? 'Wähle dein Team' : `Wähle aus: ${pickerSliceNoun.value}`
  }
  if (pickerLevel.value === 1 && showProgramLevel.value) {
    return 'Wähle dein Programm'
  }
  return 'Wähle deine Rolle'
})

const pickerPath = computed((): string[] => {
  const path: string[] = []
  if (pickerLevel.value >= 2 && showProgramLevel.value) {
    if (pickerProgramKey.value === 'allgemein') {
      path.push('Alle Programme')
    } else {
      const program = programRows.value.find((p) => p.id === pickerProgramKey.value)
      if (program) path.push(program.display_name || program.official_name || 'Programm')
    }
  }
  if (pickerLevel.value === 3 && pickerRole.value) path.push(pickerRole.value.name)
  return path
})

function openRoleSheet() {
  if (props.printFit) return
  closeFilterMenu()
  closeDetail()
  closeEntityInfo()
  resetPickerToTop()
  activeSheet.value = 'role'
  roleSheetOpen.value = true
  resetSheetDrag()
}

function openDayApp(path: string | null) {
  if (!path) return
  void router.push(path)
}

function onCheckInClick() {
  openDayApp(checkInPath.value)
}

function onCockpitClick() {
  openDayApp(cockpitPath.value)
}

function closeRoleSheet() {
  roleSheetOpen.value = false
  resetSheetDrag()
}

function onSheetPointerDown(
    e: PointerEvent,
    fromBody = false,
    kind: 'detail' | 'role' = 'detail',
) {
  if (e.pointerType === 'mouse' && e.button !== 0) return
  activeSheet.value = kind
  if (fromBody) {
    const hit = e.target as HTMLElement | null
    if (hit?.closest('button, a, input, textarea, select, label')) return
    const body = kind === 'role' ? roleBodyEl.value : detailBodyEl.value
    if (body && body.scrollTop > 2) return
  }
  sheetDragFromBody = fromBody
  sheetDragStartY = e.clientY
  sheetDragging.value = true
  sheetDragY.value = 0
  sheetPointerId = e.pointerId
  ;(e.currentTarget as HTMLElement).setPointerCapture?.(e.pointerId)
}

function onSheetPointerMove(e: PointerEvent) {
  if (!sheetDragging.value || sheetPointerId !== e.pointerId) return
  const dy = e.clientY - sheetDragStartY
  if (sheetDragFromBody && dy < 0) {
    sheetDragY.value = 0
    return
  }
  sheetDragY.value = Math.max(0, dy)
}

function onSheetPointerUp(e: PointerEvent) {
  if (!sheetDragging.value || sheetPointerId !== e.pointerId) return
  const dy = sheetDragY.value
  sheetDragging.value = false
  sheetPointerId = null
  sheetDragFromBody = false
  try {
    ;(e.currentTarget as HTMLElement).releasePointerCapture?.(e.pointerId)
  } catch {
    /* already released */
  }
  if (dy >= DISMISS_DISTANCE) {
    if (activeSheet.value === 'role') closeRoleSheet()
    else closeDetail()
    return
  }
  sheetDragY.value = 0
}

const sheetPanelStyle = computed(() => ({
  '--accent': roleAccent.value,
  transform: sheetDragY.value ? `translateY(${sheetDragY.value}px)` : undefined,
  transition: sheetDragging.value ? 'none' : 'transform 0.2s ease-out',
}))

const detailSheetStyle = computed(() => ({
  '--accent': selectedItem.value ? blockAccent(selectedItem.value) : roleAccent.value,
  transform: sheetDragY.value ? `translateY(${sheetDragY.value}px)` : undefined,
  transition: sheetDragging.value ? 'none' : 'transform 0.2s ease-out',
}))

const sheetBackdropStyle = computed(() => {
  const fade = Math.max(0.12, 0.45 * (1 - sheetDragY.value / 280))
  return {background: `rgb(15 23 42 / ${fade})`}
})

async function scrollToNow() {
  await nextTick()
  requestAnimationFrame(() => {
    const container = planScrollEl.value
    const el =
        (container?.querySelector('[data-current-block="true"]') as HTMLElement | null) ||
        (container?.querySelector('[data-now-line="true"]') as HTMLElement | null) ||
        (document.querySelector('[data-current-block="true"]') as HTMLElement | null) ||
        (document.querySelector('[data-now-line="true"]') as HTMLElement | null)
    if (!el) return
    if (container) {
      const cRect = container.getBoundingClientRect()
      const eRect = el.getBoundingClientRect()
      const delta = eRect.top - cRect.top - container.clientHeight / 2 + eRect.height / 2
      container.scrollBy({top: delta, behavior: 'smooth'})
      return
    }
    el.scrollIntoView({behavior: 'smooth', block: 'center'})
  })
}

/** The same two blues that tell the Explore groups apart in Teams > Reihenfolge. */
function sectionColor(section: string): string {
  return EXPLORE_GROUP_COLOR[section === 'Vormittag' ? 1 : 2]
}

function filteredOptions(role: Role): RoleOption[] {
  const q = roleFilter.value.trim().toLowerCase()
  if (!q) return role.options
  return role.options.filter((o) => `${o.label} ${o.organization ?? ''}`.toLowerCase().includes(q))
}

function showRoleSearch(role: Role): boolean {
  return role.options.length > 8
}

type StoredPrefs = {
  role: number | null
  team: number | null
  lane: number | null
  table: number | null
  expired: boolean
}

function visitorStorageKey(planId: number) {
  return `flow:visitor-schedule:${planId}`
}

function toStoredId(value: unknown): number | null {
  if (value == null || value === '') return null
  const n = Number(value)
  return Number.isFinite(n) ? n : null
}

function readStoredPrefs(planId: number): StoredPrefs | null {
  if (typeof localStorage === 'undefined' || !planId) return null
  try {
    const raw = localStorage.getItem(visitorStorageKey(planId))
    if (!raw) return null
    const data = JSON.parse(raw) as Record<string, unknown>
    return {
      role: toStoredId(data.role),
      team: toStoredId(data.team),
      lane: toStoredId(data.lane),
      table: toStoredId(data.table),
      expired: data.expired === true,
    }
  } catch {
    return null
  }
}

function writeStoredPrefs() {
  if (props.printFit || typeof localStorage === 'undefined' || !numericPlanId.value) return
  try {
    const payload: StoredPrefs = {
      role: selectedRole.value,
      team: selectedTeam.value,
      lane: selectedLane.value,
      table: selectedTable.value,
      expired: includeExpired.value,
    }
    localStorage.setItem(visitorStorageKey(numericPlanId.value), JSON.stringify(payload))
  } catch {
    /* quota / private mode */
  }
}

function applyPrefs(prefs: Partial<StoredPrefs>) {
  if (prefs.role !== undefined) selectedRole.value = prefs.role
  if (prefs.team !== undefined) selectedTeam.value = prefs.team
  if (prefs.lane !== undefined) selectedLane.value = prefs.lane
  if (prefs.table !== undefined) selectedTable.value = prefs.table
  if (prefs.expired !== undefined) includeExpired.value = prefs.expired
}

function selectionStillValid(): boolean {
  if (selectedRole.value == null) return false
  const role = roles.value.find((r) => r.id === selectedRole.value)
  if (!role) return false
  const param = role.differentiation_parameter
  if (!param || !roleNeedsPicker(role)) return true
  let value: number | null = null
  if (param === 'team') value = selectedTeam.value
  if (param === 'lane') value = selectedLane.value
  if (param === 'table') value = selectedTable.value
  if (value == null) return false
  return role.options.some((o) => o.value === value)
}

function syncFromQuery() {
  const q = route.query
  applyPrefs({
    role: q.role != null && q.role !== '' ? Number(q.role) : null,
    team: q.team != null && q.team !== '' ? Number(q.team) : null,
    lane: q.lane != null && q.lane !== '' ? Number(q.lane) : null,
    table: q.table != null && q.table !== '' ? Number(q.table) : null,
    expired: q.expired === 'yes',
  })
}

function restorePrefsFromStorage() {
  const stored = readStoredPrefs(numericPlanId.value)
  if (!stored || stored.role == null) return false
  applyPrefs(stored)
  return true
}

async function pushQuery(next: Record<string, string | null>, persist = true) {
  if (props.printFit) return
  const query: Record<string, string> = {}
  for (const [key, raw] of Object.entries(route.query)) {
    if (key === 'role' || key === 'team' || key === 'lane' || key === 'table' || key === 'expired') continue
    const value = Array.isArray(raw) ? raw[0] : raw
    if (value) query[key] = value
  }
  const merged = {
    role: selectedRole.value != null ? String(selectedRole.value) : null,
    team: selectedTeam.value != null ? String(selectedTeam.value) : null,
    lane: selectedLane.value != null ? String(selectedLane.value) : null,
    table: selectedTable.value != null ? String(selectedTable.value) : null,
    expired: includeExpired.value ? 'yes' : 'no',
    ...next,
  }
  for (const [key, value] of Object.entries(merged)) {
    if (value != null && value !== '') query[key] = value
  }
  if (persist) writeStoredPrefs()
  await router.replace({query})
}

async function loadRoles() {
  if (!numericPlanId.value) return
  loadingRoles.value = true
  error.value = null
  unpublished.value = false
  try {
    const {data} = await axios.get(`/plans/${numericPlanId.value}/visitor/roles`, {params: printJobParams.value})
    roles.value = data.roles || []
    programs.value = data.programs || []
    publicLink.value = typeof data.public_link === 'string' && data.public_link !== '' ? data.public_link : null
    guestWifi.value = data.wifi && typeof data.wifi === 'object' ? data.wifi : null
    practiceRooms.value = data.practice_rooms && !Array.isArray(data.practice_rooms) ? data.practice_rooms : {}
    eventName.value = data.event_name || ''
    eventId.value = Number(data.event_id) || null
    eventSlug.value = typeof data.slug === 'string' && data.slug !== '' ? data.slug : null
    checkInEnabled.value = !!data.check_in_enabled
    cockpitEnabled.value = !!data.cockpit_enabled
    printQrcode.value = typeof data.qrcode === 'string' && data.qrcode !== '' ? data.qrcode : null
    printWifiQrcode.value = typeof data.wifi_qrcode === 'string' && data.wifi_qrcode !== ''
      ? data.wifi_qrcode
      : null
    eventLogos.value = []
    if (eventId.value) {
      try {
        const logos = await axios.get(`/events/${eventId.value}/logos`)
        const rows = Array.isArray(logos.data) ? logos.data : []
        eventLogos.value = rows.map((logo: EventLogo) => ({
          ...logo,
          url: sameOriginSrc(String(logo.url || '')),
        }))
      } catch {
        eventLogos.value = []
      }
    }
  } catch (e: any) {
    if (!props.printFit && isNotPublished(e)) unpublished.value = true
    else error.value = e?.response?.data?.error || 'Rollen konnten nicht geladen werden.'
  } finally {
    loadingRoles.value = false
  }
}

// Empty robot-game places nobody is named for ("volunteers wanted" line above the calendar).
const openPlaces = ref<OpenPlace[]>([])
const openPlacesExpanded = ref(false)

async function loadOpenPlaces() {
  if (props.printFit || !numericPlanId.value) {
    openPlaces.value = []
    return
  }
  try {
    const {data} = await axios.get(`/plans/${numericPlanId.value}/visitor/open-volunteer-places`)
    openPlaces.value = Array.isArray(data?.places) ? data.places : []
  } catch {
    openPlaces.value = []
  }
}

const visibleOpenPlaces = computed(() => {
  const program = selectedRoleMeta.value?.first_program ?? null
  const multiDay = eventDays.value.length > 1 && selectedDay.value != null
  return openPlaces.value.filter((place) => {
    if (program != null && place.program !== program) return false
    if (!multiDay) return true
    const start = parseBerlinWallTime(place.start)
    return start != null && berlinDayKey(start) === selectedDay.value
  })
})

const openPlaceGroups = computed(() => {
  const byProgram = new Map<number, OpenPlace[]>()
  for (const place of visibleOpenPlaces.value) {
    byProgram.set(place.program, [...(byProgram.get(place.program) ?? []), place])
  }
  return [...byProgram.entries()].map(([program, places]) => ({
    program,
    name: program === 8 ? 'Future 8+' : 'Challenge',
    checkName: program === 8 ? 'Allianz-Gespräch' : 'Robot-Check',
    places,
  }))
})

function openPlaceRound(round: number): string {
  return round === 0 ? 'Testrunde' : `Runde ${round}`
}

async function loadSchedule() {
  if (!numericPlanId.value || selectedRole.value == null) {
    groups.value = []
    selectedBlockId.value = null
    return
  }
  loadingSchedule.value = true
  error.value = null
  nowMs.value = Date.now()
  selectedBlockId.value = null
  selectedOpenPlace.value = null
  try {
    const params: Record<string, string | number> = {
      role: selectedRole.value,
      expired: includeExpired.value ? 'yes' : 'no',
      ...printJobParams.value,
    }
    if (selectedTeam.value != null) params.team = selectedTeam.value
    if (selectedLane.value != null) params.lane = selectedLane.value
    if (selectedTable.value != null) params.table = selectedTable.value

    const {data} = await axios.get(`/plans/${numericPlanId.value}/visitor/schedule`, {params})
    groups.value = data.groups || []
    void loadOpenPlaces()
    // Same "now" the API used for expired filtering (Europe/Berlin)
    const apiNow = parseBerlinWallTime(data.now)
    if (apiNow != null) nowMs.value = apiNow
    else nowMs.value = Date.now()
    await nextTick()

    if (!props.printFit) {
      const current = timedGroups.value.find((b) => b.current)
      if (current) selectedBlockId.value = current.group.activity_group_id
      await scrollToNow()
    }
  } catch (e: any) {
    if (!props.printFit && isNotPublished(e)) unpublished.value = true
    else error.value = e?.response?.data?.error || 'Online-Zeitplan konnte nicht geladen werden.'
    groups.value = []
  } finally {
    loadingSchedule.value = false
  }
}

async function applyRole(
    role: Role,
    slice: {team?: number | null, lane?: number | null, table?: number | null} = {},
) {
  closeEntityInfo()
  selectedRole.value = role.id
  selectedTeam.value = slice.team ?? null
  selectedLane.value = slice.lane ?? null
  selectedTable.value = slice.table ?? null
  roleFilter.value = ''
  await pushQuery({
    role: String(role.id),
    team: selectedTeam.value != null ? String(selectedTeam.value) : null,
    lane: selectedLane.value != null ? String(selectedLane.value) : null,
    table: selectedTable.value != null ? String(selectedTable.value) : null,
  })
  closeRoleSheet()
  await loadSchedule()
}

async function selectOption(role: Role, option: RoleOption) {
  const parameter = option.parameter || role.differentiation_parameter
  const slice: {team?: number | null, lane?: number | null, table?: number | null} = {}
  if (parameter === 'team' && option.value != null) slice.team = Number(option.value)
  if (parameter === 'lane' && option.value != null) slice.lane = Number(option.value)
  if (parameter === 'table' && option.value != null) slice.table = Number(option.value)
  await applyRole(role, slice)
}

async function onRoleClick(role: Role) {
  if (!roleNeedsPicker(role)) {
    await applyRole(role)
    return
  }
  pickerRole.value = role
  pickerLevel.value = 3
  roleFilter.value = ''
}

function onProgramRowClick(programId: number | 'allgemein') {
  pickerProgramKey.value = programId
  pickerLevel.value = 2
}

async function goToOverview() {
  closeEntityInfo()
  selectedRole.value = null
  selectedTeam.value = null
  selectedLane.value = null
  selectedTable.value = null
  groups.value = []
  closeRoleSheet()
  await pushQuery({
    role: null,
    team: null,
    lane: null,
    table: null,
    expired: includeExpired.value ? 'yes' : 'no',
  }, false)
}

async function toggleExpired() {
  includeExpired.value = !includeExpired.value
  await pushQuery({expired: includeExpired.value ? 'yes' : 'no'})
}

function toggleFilterMenu() {
  filterOpen.value = !filterOpen.value
}

function closeFilterMenu() {
  filterOpen.value = false
}

async function onUpcomingFilterChange() {
  await toggleExpired()
  closeFilterMenu()
}

function onDocumentPointerDown(event: PointerEvent) {
  if (!filterOpen.value) return
  const target = event.target as Node | null
  const root = filterRootEl.value
  if (root && target && !root.contains(target)) closeFilterMenu()
}

function openEntityInfo(
    kind: EntityKind,
    value: number | null | undefined,
    firstProgram: number | null | undefined,
    activityTypeCode?: string | null,
) {
  if (!value) return
  closeDetail()
  entityInfo.value = {
    kind,
    value,
    firstProgram: firstProgram ?? null,
    activityTypeCode: activityTypeCode ?? null,
  }
  if (kind === 'lane') void loadLaneMeetings(firstProgram ?? null, value)
  else if (kind === 'table') void loadTableMatches(firstProgram ?? null, value)
  else entityMeetings.value = []
}

async function loadLaneMeetings(program: number | null, lane: number) {
  await loadEntityMeetings('/visitor/lane-meetings', {program, lane}, 'meetings')
}

async function loadTableMatches(program: number | null, table: number) {
  await loadEntityMeetings('/visitor/table-matches', {program, table}, 'matches')
}

async function loadEntityMeetings(
    path: string,
    params: {program: number | null, lane?: number, table?: number},
    key: 'meetings' | 'matches',
) {
  const seq = ++entityMeetingsSeq
  entityMeetings.value = []
  const axis = params.lane ?? params.table ?? 0
  if (!numericPlanId.value || params.program == null || params.program < 1 || axis < 1) return
  try {
    const {data} = await axios.get(`/plans/${numericPlanId.value}${path}`, {
      params: {program: params.program, ...('lane' in params ? {lane: params.lane} : {table: params.table})},
    })
    if (seq !== entityMeetingsSeq) return
    const rows = Array.isArray(data?.[key]) ? data[key] : []
    entityMeetings.value = rows.filter((row: EntityMeeting) => (row?.team || row?.volunteer) && row.start_time)
  } catch {
    if (seq !== entityMeetingsSeq) return
  }
}

function confirmEntityInfoSwitch() {
  if (!entityInfo.value) return
  const role = matchingSliceRole(
      entityInfo.value.kind,
      entityInfo.value.firstProgram,
      entityInfo.value.activityTypeCode,
  )
  if (!role) return
  const value = entityInfo.value.value
  const slice: {team?: number | null, lane?: number | null, table?: number | null} = {
    team: null,
    lane: null,
    table: null,
  }
  slice[entityInfo.value.kind] = value
  void applyRole(role, slice)
}

function printFitAudienceRoleId(): number | null {
  const raw = route.query.role
  const value = Array.isArray(raw) ? raw[0] : raw
  if (value == null || value === '') return null
  const id = Number(value)
  if (!Number.isInteger(id) || !(PRINT_FIT_AUDIENCE_ROLE_IDS as readonly number[]).includes(id)) {
    return null
  }
  return id
}

async function resolvePrintFitSelection() {
  const id = printFitAudienceRoleId()
  const exists = id != null && roles.value.some((role) => role.id === id)
  if (!exists) {
    error.value = 'Kein Publikum-Plan für diese Auswahl.'
    selectedRole.value = null
    selectedTeam.value = null
    selectedLane.value = null
    selectedTable.value = null
    groups.value = []
    return
  }
  error.value = null
  selectedRole.value = id
  selectedTeam.value = null
  selectedLane.value = null
  selectedTable.value = null
  includeExpired.value = true
  await loadSchedule()
  await nextTick()
  measurePrintStage()
}

async function resolveSelectionAfterRoles() {
  if (props.printFit) {
    await resolvePrintFitSelection()
    return
  }
  const hasQueryRole = route.query.role != null && route.query.role !== ''
  const zeitplanQuery = (() => {
    const raw = route.query.zeitplan
    const value = Array.isArray(raw) ? raw[0] : raw
    return value === '1' || value === 'true' || value === 'yes'
  })()
  if (hasQueryRole) {
    syncFromQuery()
  } else if (props.embedded && zeitplanQuery) {
    applyPrefs({role: null, team: null, lane: null, table: null})
    if (route.query.expired == null) includeExpired.value = false
  } else if (!restorePrefsFromStorage()) {
    applyPrefs({role: null, team: null, lane: null, table: null})
    if (route.query.expired == null) includeExpired.value = false
  }

  if (selectedRole.value != null && !selectionStillValid()) {
    applyPrefs({role: null, team: null, lane: null, table: null})
    writeStoredPrefs()
  }

  if (selectedRole.value != null) {
    await pushQuery({
      role: String(selectedRole.value),
      team: selectedTeam.value != null ? String(selectedTeam.value) : null,
      lane: selectedLane.value != null ? String(selectedLane.value) : null,
      table: selectedTable.value != null ? String(selectedTable.value) : null,
      expired: includeExpired.value ? 'yes' : 'no',
    })
    await loadSchedule()
  } else {
    await pushQuery({
      role: null,
      team: null,
      lane: null,
      table: null,
      expired: includeExpired.value ? 'yes' : 'no',
    }, false)
  }
}

let timelineWidthObserver: ResizeObserver | null = null

function measureTimelineWidth() {
  const width = printTimelineEl.value?.clientWidth ?? 0
  if (width > 0 && width !== timelineWidth.value) timelineWidth.value = width
}

function stopTimelineWidthObserver() {
  timelineWidthObserver?.disconnect()
  timelineWidthObserver = null
}

function startTimelineWidthObserver() {
  stopTimelineWidthObserver()
  const el = printTimelineEl.value
  if (!el || typeof ResizeObserver === 'undefined') return
  measureTimelineWidth()
  timelineWidthObserver = new ResizeObserver(() => measureTimelineWidth())
  timelineWidthObserver.observe(el)
}

function measurePrintStage() {
  if (!props.printFit) return
  const box = printTimelineEl.value ?? planScrollEl.value
  if (!box) return
  printStageHeightPx.value = box.clientHeight
}

function stopPrintStageObserver() {
  printStageObserver?.disconnect()
  printStageObserver = null
}

function startPrintStageObserver() {
  stopPrintStageObserver()
  if (!props.printFit || typeof ResizeObserver === 'undefined') return
  measurePrintStage()
  const targets = [planScrollEl.value, printTimelineEl.value].filter(
      (el): el is HTMLElement => el != null,
  )
  if (!targets.length) return
  printStageObserver = new ResizeObserver(() => measurePrintStage())
  for (const el of targets) printStageObserver.observe(el)
}

watch([planScrollEl, printTimelineEl], () => {
  if (props.printFit) startPrintStageObserver()
  startTimelineWidthObserver()
})

watch(pageTitle, (title) => {
  if (typeof document !== 'undefined') document.title = title
}, {immediate: true})

watch(printChromePayload, (payload) => {
  if (props.printFit) emit('printChrome', payload)
}, {deep: true, immediate: true})

onMounted(async () => {
  await loadRoles()
  if (props.printFit) {
    if (!error.value) await resolvePrintFitSelection()
  } else if (!unpublished.value) {
    // Inside the public page the visit is already counted there.
    if (!props.embedded && eventId.value) logSurfaceAccess(eventId.value, 'online_schedule')
    await resolveSelectionAfterRoles()
  }

  nowTimer = setInterval(() => {
    nowMs.value = Date.now()
  }, 30000)
  document.addEventListener('pointerdown', onDocumentPointerDown)
  if (props.printFit) {
    window.addEventListener('resize', measurePrintStage)
    startPrintStageObserver()
  }
})

onUnmounted(() => {
  if (nowTimer) clearInterval(nowTimer)
  document.removeEventListener('pointerdown', onDocumentPointerDown)
  window.removeEventListener('resize', measurePrintStage)
  stopPrintStageObserver()
  stopTimelineWidthObserver()
  if (typeof document !== 'undefined') {
    document.documentElement.style.overflow = ''
    document.body.style.overflow = ''
  }
})

watch(
    () => [
      route.query.role,
      route.query.team,
      route.query.lane,
      route.query.table,
      route.query.expired,
    ],
    async (next, prev) => {
      if (prev && next.every((v, i) => v === prev[i])) return
      if (props.printFit) {
        await resolvePrintFitSelection()
        return
      }
      if (unpublished.value) return
      syncFromQuery()
      if (selectedRole.value != null) {
        writeStoredPrefs()
        await loadSchedule()
      } else {
        groups.value = []
      }
    }
)

watch(
    () => props.planId,
    async () => {
      await loadRoles()
      if (props.printFit) {
        if (!error.value) await resolvePrintFitSelection()
        return
      }
      if (!unpublished.value) await resolveSelectionAfterRoles()
    }
)

// Prevent document scroll while the plan chrome is fixed
watch(
    () => planReady.value,
    (locked) => {
      if (props.printFit || typeof document === 'undefined') return
      document.documentElement.style.overflow = locked ? 'hidden' : ''
      document.body.style.overflow = locked ? 'hidden' : ''
    },
    {immediate: true}
)
</script>

<template>
  <div
      class="public-schedule"
      :class="{
        'public-schedule--embedded': embedded,
        'public-schedule--plan-view': planReady && !printFit,
        'public-schedule--print-fit': printFit,
        'public-schedule--sheet-open': !!selectedItem || roleSheetOpen,
      }"
      :style="{'--accent': roleAccent}"
  >
    <div class="public-schedule__inner">
      <div v-if="loadingRoles" class="public-schedule__card public-schedule__card--center" role="status">
        <Spinner size="md"/>
        <span>Rollen werden geladen…</span>
      </div>

      <div v-else-if="error" class="public-schedule__card public-schedule__card--error" role="alert">
        {{ error }}
      </div>

      <div v-else-if="unpublished" class="public-schedule__card public-schedule__card--center">
        Der Online-Zeitplan ist noch nicht veröffentlicht.
      </div>

      <!-- Single plan page: role via sheet, filter for upcoming -->
      <div v-else class="public-schedule__plan">
        <header v-if="!printFit" class="public-schedule__chrome">
          <div class="public-schedule__toolbar">
            <div class="public-schedule__toolbar-main">
              <button
                  type="button"
                  class="public-schedule__role-chip"
                  :aria-expanded="roleSheetOpen"
                  aria-haspopup="dialog"
                  :aria-label="hasRoleSelection ? `Zeitplan wechseln: ${roleChipLabel}` : 'Zeitplan auswählen'"
                  @click="openRoleSheet"
              >
                <img
                    v-if="selectedRoleMeta"
                    :src="programLogo(selectedRoleMeta)"
                    :alt="programLogoAlt(selectedRoleMeta)"
                    class="public-schedule__role-chip-logo"
                />
                <span class="public-schedule__role-chip-text">
                  <span class="public-schedule__toolbar-event">
                    {{ eventName || 'Online-Zeitplan' }}
                  </span>
                  <span class="public-schedule__selection-row">
                    <span class="public-schedule__selection">{{ roleChipLabel }}</span>
                    <i class="bi bi-chevron-down public-schedule__role-chip-chevron" aria-hidden="true"/>
                  </span>
                </span>
              </button>

              <button
                  v-if="showCheckInLink"
                  type="button"
                  class="public-schedule__app-btn"
                  aria-label="Check-In"
                  title="Check-In"
                  @click="onCheckInClick"
              >
                <i class="bi bi-person-check" aria-hidden="true"/>
              </button>
              <button
                  v-if="showCockpitLink"
                  type="button"
                  class="public-schedule__app-btn"
                  aria-label="Cockpit"
                  title="Cockpit"
                  @click="onCockpitClick"
              >
                <i class="bi bi-speedometer2" aria-hidden="true"/>
              </button>
              <button
                  type="button"
                  class="public-schedule__app-btn"
                  aria-label="QR-Codes"
                  title="QR-Codes"
                  @click="qrOpen = true"
              >
                <i class="bi bi-qr-code" aria-hidden="true"/>
              </button>
            </div>

            <div v-if="hasRoleSelection && !entityInfo" ref="filterRootEl" class="public-schedule__filter">
              <button
                  type="button"
                  class="public-schedule__filter-btn"
                  :class="{'public-schedule__filter-btn--active': !includeExpired}"
                  :aria-expanded="filterOpen"
                  aria-haspopup="true"
                  :aria-label="includeExpired ? 'Filter: alles' : 'Filter: nur Kommende'"
                  @click="toggleFilterMenu"
              >
                <i
                    class="bi"
                    :class="includeExpired ? 'bi-funnel' : 'bi-funnel-fill'"
                    aria-hidden="true"
                />
              </button>
              <div
                  v-if="filterOpen"
                  class="public-schedule__filter-menu"
                  role="menu"
              >
                <label class="public-schedule__filter-option">
                  <input
                      type="checkbox"
                      class="public-schedule__filter-checkbox"
                      :checked="!includeExpired"
                      @change="onUpcomingFilterChange"
                  />
                  <span>Nur noch Kommende</span>
                </label>
              </div>
            </div>
          </div>
        </header>

        <div
            v-if="dayTabs.length && !entityInfo && !printFit"
            class="public-schedule__days"
            :style="{'--accent': roleAccent}"
            role="tablist"
            aria-label="Tag wählen"
        >
          <button
              v-for="tab in dayTabs"
              :key="tab.key"
              type="button"
              role="tab"
              class="public-schedule__day"
              :class="{'public-schedule__day--active': tab.key === selectedDay}"
              :aria-selected="tab.key === selectedDay"
              @click="selectDay(tab.key)"
          >
            <span class="public-schedule__day-weekday">{{ tab.weekday }}</span>
            <span class="public-schedule__day-date">{{ tab.date }}</span>
          </button>
        </div>

        <div ref="planScrollEl" class="public-schedule__plan-scroll">
          <div
              v-if="entityInfo"
              class="public-schedule__card public-schedule__card--entity"
              role="region"
              :aria-label="entityPageLabel || entityInfoTitle"
          >
            <h2 class="public-schedule__page-title">
              <img
                  v-if="entityInfoProgram"
                  :src="programLogo(entityInfoProgram)"
                  :alt="programLogoAlt(entityInfoProgram)"
                  class="public-schedule__page-title-logo"
              />
              <span>{{ entityInfoTitle }}</span>
            </h2>
            <div v-if="entityInfoRoom" class="public-schedule__room-hint">
              <p class="public-schedule__entity-row">
                <i class="bi bi-geo" aria-hidden="true"/>
                <span>{{ entityInfoRoom.name }}</span>
                <img
                    v-if="entityInfoRoom.accessible === false"
                    :src="notAccessibleIcon"
                    alt="Nicht barrierefrei"
                    title="Nicht barrierefrei"
                    class="public-schedule__room-access"
                />
              </p>
              <p v-if="entityInfoRoom.navigation" class="public-schedule__room-nav">
                {{ entityInfoRoom.navigation }}
              </p>
            </div>
            <div v-if="entityInfoPracticeRooms" class="public-schedule__room-hint">
              <p class="public-schedule__entity-row">
                <i class="bi bi-geo" aria-hidden="true"/>
                <span>
                  {{ entityInfoPracticeRooms.label }}:
                  <template v-for="(room, roomIndex) in entityInfoPracticeRooms.rooms" :key="room.name">
                    <template v-if="roomIndex > 0">, </template>{{ room.name }}<img
                        v-if="room.accessible === false"
                        :src="notAccessibleIcon"
                        alt="Nicht barrierefrei"
                        title="Nicht barrierefrei"
                        class="public-schedule__room-access"
                    />
                  </template>
                </span>
              </p>
              <template v-for="room in entityInfoPracticeRooms.rooms" :key="`nav-${room.name}`">
                <p v-if="room.navigation" class="public-schedule__room-nav">
                  {{ room.name }}: {{ room.navigation }}
                </p>
              </template>
            </div>
            <template v-if="entityInfo.kind === 'lane' || entityInfo.kind === 'table'">
              <p
                  v-for="(meeting, meetingIndex) in entityMeetings"
                  :key="`${meeting.start_time}-${meeting.team}-${meetingIndex}`"
                  class="public-schedule__entity-row"
              >
                <span>{{ timeLabel(meeting.start_time) }}</span>
                <button
                    v-if="meeting.team"
                    type="button"
                    class="public-schedule__entity-team"
                    @click="openEntityInfo('team', meeting.team, entityInfo.firstProgram)"
                >
                  {{ meeting.label }}
                  <span v-if="meeting.volunteer" class="public-schedule__volunteer-tag">freiwillig</span>
                </button>
                <span v-else>{{ meeting.label }}</span>
              </p>
            </template>
            <template v-else-if="entityInfo.kind === 'team'">
              <p v-if="entityInfoOrganization" class="public-schedule__entity-row">
                <i class="bi bi-building" aria-hidden="true"/>
                {{ entityInfoOrganization }}
              </p>
              <p v-if="entityInfoLocation" class="public-schedule__entity-row">
                <i class="bi bi-geo-alt" aria-hidden="true"/>
                {{ entityInfoLocation }}
              </p>
              <div
                  v-if="entityInfoLocation && eventId"
                  class="public-schedule__entity-map"
              >
                <EventMap
                    v-if="!printFit"
                    :address="entityInfoLocation"
                    :event-id="eventId"
                    :event-name="entityInfoTitle || 'Team'"
                    :show-q-r-code="false"
                />
              </div>
            </template>
            <div class="public-schedule__page-actions">
              <button
                  v-if="entityInfoRole"
                  type="button"
                  class="public-schedule__primary-action"
                  @click="confirmEntityInfoSwitch"
              >
                {{ entityInfoCta }}
              </button>
              <button type="button" class="public-schedule__text-action" @click="closeEntityInfo">
                <i class="bi bi-chevron-left" aria-hidden="true"/>
                Zurück zu deinem Zeitplan
              </button>
            </div>
          </div>

          <div
              v-else-if="!printFit && !hasRoleSelection"
              class="public-schedule__card public-schedule__card--center public-schedule__card--overview"
          >
            <h2 class="public-schedule__page-title">
              Willkommen zum {{ eventName || 'dieser Veranstaltung' }}
            </h2>
            <div
                v-if="programs.length"
                class="public-schedule__overview-programs"
            >
              <img
                  v-for="program in programs"
                  :key="program.id"
                  :src="programLogo(program)"
                  :alt="programLogoAlt(program)"
                  class="public-schedule__overview-program-logo"
              />
            </div>
            <template v-if="eventLogos.length">
              <p class="public-schedule__overview-sponsors-label">
                Mit freundlicher Unterstützung von
              </p>
              <div class="public-schedule__overview-sponsors">
                <a
                    v-for="logo in eventLogos"
                    :key="logo.id"
                    class="public-schedule__overview-sponsor"
                    :class="{'public-schedule__overview-sponsor--static': !logo.link}"
                    :href="logo.link || undefined"
                    :rel="logo.link ? 'noopener noreferrer' : undefined"
                    :target="logo.link ? '_blank' : undefined"
                    @click="!logo.link && $event.preventDefault()"
                >
                  <img :alt="logo.title || 'Logo'" :src="logo.url"/>
                </a>
              </div>
            </template>
            <p class="public-schedule__overview-hint">
              Wähle aus, wer du bist – dann siehst du deinen persönlichen Zeitplan.
            </p>
            <button
                type="button"
                class="public-schedule__primary-action"
                @click="openRoleSheet"
            >
              Meinen Zeitplan wählen
            </button>
            <button
                v-if="canLeaveToPublicPage"
                type="button"
                class="public-schedule__overview-leave"
                @click="leaveToPublicPage"
            >
              Zurück zur öffentlichen Seite
            </button>
          </div>

          <div
              v-else-if="loadingSchedule"
              class="public-schedule__card public-schedule__card--center"
              role="status"
          >
            <Spinner size="md"/>
            <span>Online-Zeitplan wird geladen…</span>
          </div>

          <div
              v-else-if="!timedGroups.length"
              class="public-schedule__card public-schedule__card--center"
          >
            Keine Einträge für diese Auswahl.
            <button
                v-if="!printFit && !includeExpired"
                type="button"
                class="public-schedule__text-action"
                @click="toggleExpired"
            >
              Vergangene auch anzeigen
            </button>
          </div>

            <div
                v-else
                class="public-schedule__calendar"
                :style="printFit ? {pointerEvents: 'none'} : undefined"
                aria-label="Tageskalender im Zeitmaßstab"
            >
              <div v-if="!printFit && visibleOpenPlaces.length" class="public-schedule__volunteers">
                <button
                    type="button"
                    class="public-schedule__volunteers-toggle"
                    :aria-expanded="openPlacesExpanded"
                    @click="openPlacesExpanded = !openPlacesExpanded"
                >
                  <i class="bi bi-people-fill" aria-hidden="true"/>
                  <span>Freiwillige für zusätzliche Matches ohne Wertung gesucht</span>
                  <strong class="public-schedule__volunteers-count">{{ visibleOpenPlaces.length }}</strong>
                  <i class="bi" :class="openPlacesExpanded ? 'bi-chevron-up' : 'bi-chevron-down'" aria-hidden="true"/>
                </button>
                <div v-if="openPlacesExpanded" class="public-schedule__volunteers-list">
                  <template v-for="group in openPlaceGroups" :key="group.program">
                    <p v-if="openPlaceGroups.length > 1" class="public-schedule__volunteers-program">{{ group.name }}</p>
                    <button
                        v-for="place in group.places"
                        :key="`${place.program}-${place.start}-${place.table}`"
                        type="button"
                        class="public-schedule__volunteers-row"
                        :disabled="!place.group"
                        @click="openOpenPlace(place)"
                    >
                      <span>
                        <strong>{{ openPlaceRound(place.round) }}</strong>
                        <span v-if="place.check_start"> · {{ group.checkName }} {{ timeLabel(place.check_start) }}</span>
                        <span> · Match {{ timeLabel(place.start) }}</span>
                        <span> · {{ place.table_label }}</span>
                        <span> · {{ place.opponent_label }}</span>
                      </span>
                      <i class="bi bi-chevron-right" aria-hidden="true"/>
                    </button>
                  </template>
                  <p class="public-schedule__volunteers-note">
                    Das Match zählt nur für das andere Team. Wer mitspielt, tut es freiwillig und ohne Wertung.
                  </p>
                </div>
              </div>
              <p v-if="hiddenPastCount" class="public-schedule__past-hint">
                <i class="bi bi-funnel-fill" aria-hidden="true"/>
                <span>
                  {{ hiddenPastCount === 1 ? '1 vergangener Programmpunkt ausgeblendet' : `${hiddenPastCount} vergangene Programmpunkte ausgeblendet` }}
                </span>
                <button type="button" class="public-schedule__past-hint-btn" @click="toggleExpired">
                  Anzeigen
                </button>
              </p>
              <div
                  ref="printTimelineEl"
                  class="public-schedule__timeline"
                  :style="printFit
                    ? {
                      height: '100%',
                      '--gutter': `${GUTTER}px`,
                      '--ppm': `${pxPerMinute}px`,
                    }
                    : {
                      height: `${timelineHeight}px`,
                      '--gutter': `${GUTTER}px`,
                      '--ppm': `${pxPerMinute}px`,
                    }"
              >
                <div
                    v-for="hour in hourMarks"
                    :key="hour"
                    class="public-schedule__hour"
                    :style="hourStyle(hour)"
                >
                  <span class="public-schedule__hour-label">{{ formatHourMark(hour) }}</span>
                  <span class="public-schedule__hour-line" aria-hidden="true"/>
                </div>

                <div
                    v-if="!printFit && nowTop != null"
                    class="public-schedule__now"
                    :style="{top: `${nowTop}px`}"
                    data-now-line="true"
                >
                  <span class="public-schedule__now-dot"/>
                  <span class="public-schedule__now-line"/>
                  <span class="public-schedule__now-label">{{ clockLabel() }}</span>
                </div>

                <button
                    v-for="block in calendarBlocks"
                    :key="block.group.activity_group_id"
                    type="button"
                    class="public-schedule__block"
                    :class="{
                      'public-schedule__block--band': block.isBand,
                      'public-schedule__block--current': block.current,
                      'public-schedule__block--past': block.past,
                      'public-schedule__block--selected': selectedBlockId === block.group.activity_group_id,
                      'public-schedule__block--compact': !block.isBand && block.height < 44,
                      'public-schedule__block--narrow': !block.isBand && block.overlapCols >= 3,
                    }"
                    :style="blockStyle(block)"
                    :data-current-block="block.current ? 'true' : undefined"
                    :data-event-id="block.group.activity_group_id"
                    @click="selectBlock(block)"
                >
                  <template v-if="block.isBand">
                    <div class="public-schedule__band-label">
                      <span v-if="bandRows(block).time" class="public-schedule__band-meta">
                        {{ timeLabel(block.group.start_time) }}–{{ timeLabel(block.group.end_time) }}<template v-if="bandRows(block).duration"> · {{ durationLabel(block.durationMin) }}</template>
                      </span>
                      <span
                          v-if="bandRows(block).title"
                          class="public-schedule__band-title"
                          :class="{'public-schedule__band-title--two': bandRows(block).titleLines === 2}"
                      >
                        {{ block.group.group_meta?.name || 'Programmpunkt' }}
                      </span>
                      <span v-if="bandRows(block).room" class="public-schedule__band-meta public-schedule__band-room">
                        <i class="bi bi-geo" aria-hidden="true"/>
                        <span>{{ roomListLabel(block.rooms) }}</span>
                        <img
                            v-if="block.rooms.length === 1 && block.rooms[0].accessible === false"
                            :src="notAccessibleIcon"
                            alt="Nicht barrierefrei"
                            title="Nicht barrierefrei"
                            class="public-schedule__room-access"
                        />
                      </span>
                    </div>
                  </template>
                  <template v-else>
                    <div class="public-schedule__block-accent" aria-hidden="true"/>
                    <div
                        class="public-schedule__block-body"
                        :class="{'public-schedule__block-body--tight': blockRows(block).tight}"
                    >
                      <div v-if="blockRows(block).time" class="public-schedule__block-meta">
                        <span>{{ timeLabel(block.group.start_time) }}–{{ timeLabel(block.group.end_time) }}</span>
                        <span v-if="ownPresentationStart(block.group)" class="public-schedule__block-own">
                          Ihr: {{ timeLabel(ownPresentationStart(block.group)) }}
                        </span>
                        <span v-else-if="blockRows(block).duration" class="public-schedule__block-dur">
                          {{ durationLabel(block.durationMin) }}
                        </span>
                      </div>
                      <div
                          v-if="blockRows(block).title"
                          class="public-schedule__block-title"
                          :class="{'public-schedule__block-title--two': blockRows(block).titleLines === 2}"
                      >
                        <span
                            v-if="!blockRows(block).time && ownPresentationStart(block.group)"
                            class="public-schedule__block-own"
                        >Ihr: {{ timeLabel(ownPresentationStart(block.group)) }} ·</span>
                        {{ block.group.group_meta?.name || 'Programmpunkt' }}
                      </div>
                      <div v-if="blockRows(block).room" class="public-schedule__block-room">
                        <i class="bi bi-geo" aria-hidden="true"/>
                        <span>{{ roomListLabel(block.rooms) }}</span>
                        <img
                            v-if="block.rooms.length === 1 && block.rooms[0].accessible === false"
                            :src="notAccessibleIcon"
                            alt="Nicht barrierefrei"
                            title="Nicht barrierefrei"
                            class="public-schedule__room-access"
                        />
                      </div>
                    </div>
                  </template>
                </button>
              </div>
            </div>
        </div>
      </div>
    </div>

    <!-- Role picker sheet -->
    <Teleport to="body">
      <div
          v-if="!printFit && roleSheetOpen"
          class="public-schedule__sheet"
          role="dialog"
          aria-modal="true"
          aria-label="Rolle wählen"
      >
        <button
            type="button"
            class="public-schedule__sheet-backdrop"
            aria-label="Rollenauswahl schließen"
            :style="sheetBackdropStyle"
            @click="closeRoleSheet"
        />
        <section
            class="public-schedule__detail-panel public-schedule__role-panel"
            :class="{'public-schedule__detail-panel--dragging': sheetDragging && activeSheet === 'role'}"
            :style="sheetPanelStyle"
        >
          <div
              class="public-schedule__detail-head"
              @pointerdown="onSheetPointerDown($event, false, 'role')"
              @pointermove="onSheetPointerMove"
              @pointerup="onSheetPointerUp"
              @pointercancel="onSheetPointerUp"
          >
            <div class="public-schedule__sheet-handle" aria-hidden="true"/>
            <div class="public-schedule__detail-head-row public-schedule__picker-head">
              <button
                  v-if="!pickerAtTop"
                  type="button"
                  class="public-schedule__picker-back"
                  aria-label="Zurück"
                  @pointerdown.stop
                  @click="pickerGoBack"
              >
                <i class="bi bi-chevron-left" aria-hidden="true"/>
              </button>
              <div class="public-schedule__picker-lead">
                <p v-if="pickerPath.length" class="public-schedule__picker-path">
                  {{ pickerPath.join(' › ') }}
                </p>
                <p class="public-schedule__picker-step">{{ pickerLead }}</p>
              </div>
              <p class="public-schedule__picker-aside">
                … oder zum
                <button
                    type="button"
                    class="public-schedule__picker-overview"
                    @pointerdown.stop
                    @click="goToOverview"
                >
                  Überblick
                </button>
              </p>
            </div>
          </div>

          <div
              ref="roleBodyEl"
              class="public-schedule__detail-body public-schedule__role-sheet-body"
              @pointerdown="onSheetPointerDown($event, true, 'role')"
              @pointermove="onSheetPointerMove"
              @pointerup="onSheetPointerUp"
              @pointercancel="onSheetPointerUp"
          >
            <div class="public-schedule__role-list">
              <template v-if="pickerLevel === 1">
                <button
                    v-if="showAllgemein"
                    type="button"
                    class="public-schedule__role-btn"
                    @click="onProgramRowClick('allgemein')"
                >
                  <img
                      :src="programLogo(ALLGEMEIN_LOGO)"
                      :alt="programLogoAlt(ALLGEMEIN_LOGO)"
                      class="public-schedule__role-logo"
                  />
                  <span class="public-schedule__role-name">Alle Programme zusammen</span>
                  <i class="bi bi-chevron-right public-schedule__role-chevron" aria-hidden="true"/>
                </button>
                <button
                    v-for="program in programRows"
                    :key="program.id"
                    type="button"
                    class="public-schedule__role-btn"
                    @click="onProgramRowClick(program.id)"
                >
                  <img
                      :src="programLogo(program)"
                      :alt="programLogoAlt(program)"
                      class="public-schedule__role-logo"
                  />
                  <span class="public-schedule__role-name">
                    <ProgramOfficialName :html="program.official_name || program.display_name"/>
                  </span>
                  <i class="bi bi-chevron-right public-schedule__role-chevron" aria-hidden="true"/>
                </button>
              </template>

              <template v-else-if="pickerLevel === 2">
                <div
                    v-for="role in pickerLevel2Roles"
                    :key="role.id"
                    class="public-schedule__role-item"
                >
                  <button
                      type="button"
                      class="public-schedule__role-btn"
                      @click="onRoleClick(role)"
                  >
                    <span
                        class="public-schedule__role-accent"
                        :style="{background: roleAccentHex(role)}"
                        aria-hidden="true"
                    />
                    <img
                        :src="programLogo(role)"
                        :alt="programLogoAlt(role)"
                        class="public-schedule__role-logo"
                    />
                    <span class="public-schedule__role-name">{{ role.name }}</span>
                    <i class="bi bi-chevron-right public-schedule__role-chevron" aria-hidden="true"/>
                  </button>
                </div>
              </template>

              <div v-else-if="pickerRole" class="public-schedule__role-item public-schedule__role-item--open">
                <div class="public-schedule__options">
                  <div v-if="showRoleSearch(pickerRole)" class="public-schedule__search-wrap">
                    <input
                        v-model="roleFilter"
                        type="search"
                        enterkeyhint="search"
                        autocomplete="off"
                        class="public-schedule__search"
                        placeholder="Suchen…"
                        :aria-label="`${pickerRole.name} suchen`"
                    />
                  </div>
                  <template
                      v-for="(option, idx) in filteredOptions(pickerRole)"
                      :key="`${pickerRole.id}-${idx}-${option.value}`"
                  >
                  <div
                      v-if="option.section && option.section !== filteredOptions(pickerRole)[idx - 1]?.section"
                      class="public-schedule__option-section"
                  >
                    <span
                        class="public-schedule__option-section-dot"
                        :style="{background: sectionColor(option.section)}"
                        aria-hidden="true"
                    />
                    {{ option.section }}
                  </div>
                  <button
                      type="button"
                      class="public-schedule__option-btn"
                      :class="{'public-schedule__option-btn--section': option.section}"
                      :style="option.section ? {'--section-color': sectionColor(option.section)} : undefined"
                      @click="pickerRole && selectOption(pickerRole, option)"
                  >
                    <img
                        :src="programLogo(pickerRole)"
                        :alt="programLogoAlt(pickerRole)"
                        class="public-schedule__role-logo"
                    />
                    <span
                        class="public-schedule__option-label"
                        :class="{'line-through opacity-50': option.noshow}"
                    >
                      {{ option.label }}
                      <span v-if="option.organization" class="public-schedule__option-org">· {{ option.organization }}</span>
                    </span>
                    <i class="bi bi-chevron-right opacity-40" aria-hidden="true"/>
                  </button>
                  </template>
                  <p v-if="filteredOptions(pickerRole).length === 0" class="public-schedule__empty-filter">
                    Keine Treffer.
                  </p>
                </div>
              </div>
            </div>
          </div>
        </section>
      </div>
    </Teleport>

    <!-- Event detail sheet -->
    <Teleport to="body">
      <div
          v-if="!printFit && selectedItem"
          class="public-schedule__sheet"
          role="dialog"
          aria-modal="true"
          :aria-label="selectedItem.group.group_meta?.name || 'Programmpunkt'"
      >
        <button
            type="button"
            class="public-schedule__sheet-backdrop"
            aria-label="Details schließen"
            :style="sheetBackdropStyle"
            @click="closeDetail"
        />
        <section
            class="public-schedule__detail-panel"
            :class="{
              'public-schedule__detail-panel--current': selectedItem.current,
              'public-schedule__detail-panel--dragging': sheetDragging && activeSheet === 'detail',
            }"
            :style="detailSheetStyle"
        >
          <div
              class="public-schedule__detail-head"
              @pointerdown="onSheetPointerDown($event, false, 'detail')"
              @pointermove="onSheetPointerMove"
              @pointerup="onSheetPointerUp"
              @pointercancel="onSheetPointerUp"
          >
            <div class="public-schedule__sheet-handle" aria-hidden="true"/>
            <div class="public-schedule__detail-head-row">
              <div>
                <p v-if="selectedItem.current" class="public-schedule__detail-kicker">Läuft gerade</p>
                <h3 class="public-schedule__detail-title">
                  {{ selectedItem.group.group_meta?.name || 'Programmpunkt' }}
                </h3>
                <p class="public-schedule__detail-time">
                  {{ timeLabel(selectedItem.group.start_time) }}
                  – {{ timeLabel(selectedItem.group.end_time) }}
                  <span class="opacity-70"> · {{ durationLabel(selectedItem.durationMin) }}</span>
                </p>
              </div>
              <button
                  type="button"
                  class="public-schedule__detail-close"
                  aria-label="Schließen"
                  @pointerdown.stop
                  @click="closeDetail"
              >
                <i class="bi bi-x-lg" aria-hidden="true"/>
              </button>
            </div>
          </div>

          <div
              ref="detailBodyEl"
              class="public-schedule__detail-body"
              @pointerdown="onSheetPointerDown($event, true, 'detail')"
              @pointermove="onSheetPointerMove"
              @pointerup="onSheetPointerUp"
              @pointercancel="onSheetPointerUp"
          >
            <p
                v-if="selectedItem.group.group_meta?.description"
                class="public-schedule__detail-desc"
            >
              {{ selectedItem.group.group_meta.description }}
            </p>
            <p v-if="groupInfoLink(selectedItem.group)" class="public-schedule__detail-link">
              <a
                  :href="groupInfoLink(selectedItem.group)!"
                  target="_blank"
                  rel="noopener noreferrer"
              >
                Weitere Infos
                <i class="bi bi-box-arrow-up-right" aria-hidden="true"/>
              </a>
            </p>

            <div v-if="selectedItem.rooms.length" class="public-schedule__detail-room">
              <p
                  v-for="room in selectedItem.rooms"
                  :key="room.name"
                  class="public-schedule__entity-row"
              >
                <i class="bi bi-geo" aria-hidden="true"/>
                <span>{{ room.name }}</span>
                <img
                    v-if="selectedItem.rooms.length === 1 && room.accessible === false"
                    :src="notAccessibleIcon"
                    alt="Nicht barrierefrei"
                    title="Nicht barrierefrei"
                    class="public-schedule__room-access"
                />
              </p>
              <p
                  v-if="selectedItem.rooms.length === 1 && selectedItem.rooms[0].navigation"
                  class="public-schedule__room-nav"
              >
                {{ selectedItem.rooms[0].navigation }}
              </p>
            </div>

            <template v-if="hasExpandableDetail(selectedItem.group)">
              <p
                  v-if="detailNameMode(selectedItem.group) === 'once'"
                  class="public-schedule__activities-caption"
              >
                {{ detailActivities(selectedItem.group)[0]?.activity_name }}
              </p>
              <ul class="public-schedule__activities">
                <li
                    v-for="block in detailTimeBlocks(selectedItem.group)"
                    :key="block.key"
                    class="public-schedule__activity"
                >
                  <div class="public-schedule__activity-time">
                    <span>{{ timeLabel(block.start) }}</span>
                    <span v-if="block.end" class="public-schedule__activity-end">
                      bis {{ timeLabel(block.end) }}
                    </span>
                  </div>
                  <div class="public-schedule__activity-main">
                    <template v-for="activity in block.activities" :key="activity.activity_id">
                      <div
                          v-if="detailNameMode(selectedItem.group) === 'each' || !activityHasLinks(activity)"
                          class="public-schedule__activity-name"
                      >
                        {{ activity.activity_name || 'Aktivität' }}
                      </div>
                      <div
                          v-for="(row, rowIndex) in activityLinkRows(activity)"
                          :key="rowIndex"
                          class="public-schedule__pairing"
                      >
                        <button
                            v-if="row.place"
                            type="button"
                            class="public-schedule__pairing-place"
                            @click="openEntityInfo(row.place.kind, row.place.value, activity.meta?.first_program_id, activity.activity_type_code)"
                        >
                          {{ row.place.label }}
                        </button>
                        <span v-else aria-hidden="true"/>
                        <span
                            v-if="row.team?.empty"
                            class="public-schedule__pairing-team public-schedule__pairing-team--static"
                        >
                          <span class="public-schedule__pairing-team-name">{{ row.team.label }}</span>
                        </span>
                        <button
                            v-else-if="row.team"
                            type="button"
                            class="public-schedule__pairing-team"
                            :class="{'public-schedule__pairing-team--own': isOwnPresentation(activity)}"
                            @click="openEntityInfo('team', row.team.value, activity.meta?.first_program_id)"
                        >
                          <span
                              class="public-schedule__pairing-team-name"
                              :class="{'line-through opacity-50': row.team.noshow}"
                          >{{ row.team.label }}</span>
                          <span v-if="row.team.volunteer" class="public-schedule__volunteer-tag">freiwillig</span>
                          <span v-if="isOwnPresentation(activity)" class="public-schedule__pairing-own">Euer Auftritt</span>
                          <i class="bi bi-chevron-right" aria-hidden="true"/>
                        </button>
                        <span v-else class="public-schedule__pairing-empty">–</span>
                      </div>
                    </template>
                  </div>
                </li>
              </ul>
            </template>
          </div>
        </section>
      </div>
    </Teleport>
    <div v-if="qrOpen" class="public-schedule__qr-overlay" role="dialog" aria-modal="true" aria-label="QR-Codes">
    <button type="button" class="public-schedule__sheet-backdrop" aria-label="Schließen" @click="qrOpen = false"/>
    <DayAppQrPanel
        class="public-schedule__qr-panel"
        :wifi="guestWifi"
        :public-link="publicLink"
        @back="qrOpen = false"
    />
  </div>
</div>
</template>

<style scoped>
.public-schedule {
  --accent: #ea580c;
  min-height: 100dvh;
  width: 100%;
  background: #f8fafc;
  color: #111827;
  overflow-x: hidden;
  -webkit-tap-highlight-color: transparent;
  padding:
      env(safe-area-inset-top, 0px)
      env(safe-area-inset-right, 0px)
      env(safe-area-inset-bottom, 0px)
      env(safe-area-inset-left, 0px);
}

/* Poster mode: fill the wrapper body slot; chrome lives in PublicSchedulePrint. */
.public-schedule--print-fit {
  height: 100%;
  min-height: 0;
  overflow: hidden;
  background: #fff;
  padding: 0;
  font-family: var(--font-sans);
}

.public-schedule--print-fit .public-schedule__hour-label,
.public-schedule--print-fit .public-schedule__band-title,
.public-schedule--print-fit .public-schedule__block-title {
  font-weight: 700;
}

.public-schedule--print-fit .public-schedule__inner {
  height: 100%;
  min-height: 0;
  display: flex;
  flex-direction: column;
}

.public-schedule--print-fit .public-schedule__plan,
.public-schedule--print-fit .public-schedule__plan-scroll {
  overflow: hidden;
}

.public-schedule--print-fit .public-schedule__plan-scroll {
  box-sizing: border-box;
  padding-top: 0.7rem;
  padding-bottom: 0.7rem;
}

.public-schedule--print-fit .public-schedule__calendar,
.public-schedule--print-fit .public-schedule__timeline {
  height: 100%;
}

.public-schedule--print-fit .public-schedule__card--center {
  flex: 1;
  min-height: 0;
}

.public-schedule--print-fit .public-schedule__calendar {
  pointer-events: none;
}

@media print {
  /* Safari PDF: hatches/30-min stripes flatten badly; keep solids. */
  .public-schedule--print-fit .public-schedule__timeline {
    background: #fff !important;
  }

  .public-schedule--print-fit .public-schedule__block--band {
    background: #f1f5f9 !important;
  }
}

.public-schedule--plan-view,
.public-schedule--embedded.public-schedule--plan-view {
  height: 100%;
  max-height: 100dvh;
  min-height: 100%;
  width: 100%;
  max-width: none;
  margin: 0;
  padding: 0;
  overflow: hidden;
  display: flex;
  flex-direction: column;
  background: #fff;
}

.public-schedule--plan-view .public-schedule__inner {
  flex: 1;
  min-height: 0;
  max-width: none;
  width: 100%;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
}

.public-schedule--embedded {
  min-height: 100%;
  height: 100%;
  padding: 0;
}

.public-schedule__inner {
  width: 100%;
  max-width: none;
  margin: 0;
  padding: 0;
}

.public-schedule__picker {
  min-height: 100dvh;
  background: #fff;
  display: flex;
  flex-direction: column;
}

.public-schedule--embedded .public-schedule__picker {
  min-height: 100%;
}

.public-schedule__picker-header {
  padding: 1rem 1rem 0.85rem;
  border-bottom: 1px solid #e5e7eb;
  background: #fff;
}

.public-schedule__role-list {
  flex: 1;
  padding-bottom: max(1.5rem, env(safe-area-inset-bottom, 0px));
}

.public-schedule__role-section {
  padding-top: 0.85rem;
}

.public-schedule__role-section + .public-schedule__role-section {
  border-top: 1px solid #f3f4f6;
  margin-top: 0.35rem;
}

.public-schedule__role-section-label {
  display: flex;
  align-items: center;
  gap: 0.45rem;
  padding: 0.35rem 1rem 0.45rem;
  font-size: 0.7rem;
  font-weight: 800;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  color: #6b7280;
}

.public-schedule__role-section-dot {
  width: 0.45rem;
  height: 0.45rem;
  border-radius: 999px;
  flex-shrink: 0;
}

.public-schedule__role-item {
  border-bottom: 1px solid #f3f4f6;
}

.public-schedule__role-item--open {
  background: #fafafa;
}

.public-schedule__plan {
  flex: 1;
  min-height: 0;
  display: flex;
  flex-direction: column;
  position: relative;
}

.public-schedule__chrome {
  flex-shrink: 0;
  z-index: 30;
  background: #fff;
  border-bottom: 1px solid #e5e7eb;
}

.public-schedule__plan-scroll {
  flex: 1;
  min-height: 0;
  overflow-x: hidden;
  overflow-y: auto;
  -webkit-overflow-scrolling: touch;
  overscroll-behavior: contain;
  background: #fff;
}

.public-schedule__plan-scroll > .public-schedule__card {
  margin: 1rem 0.75rem;
  border-radius: 0.75rem;
  box-shadow: none;
  border: 1px solid #e5e7eb;
}

.public-schedule__eyebrow {
  font-size: 0.7rem;
  font-weight: 700;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  color: #c2410c;
}

.public-schedule__title {
  margin-top: 0.15rem;
  font-size: clamp(1.35rem, 5.5vw, 1.75rem);
  font-weight: 800;
  line-height: 1.2;
  letter-spacing: -0.02em;
}

.public-schedule__lead {
  margin-top: 0.35rem;
  font-size: 0.9375rem;
  line-height: 1.4;
  color: #4b5563;
}

.public-schedule__stack {
  display: flex;
  flex-direction: column;
  gap: 0.65rem;
}

.public-schedule__card {
  margin: 1rem 0.75rem;
  border-radius: 0.9rem;
  background: #fff;
  box-shadow: 0 1px 2px rgb(0 0 0 / 0.06);
  padding: 1.1rem 0.95rem;
}

.public-schedule__card--center {
  text-align: center;
  color: #4b5563;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.75rem;
}

.public-schedule__card--entity {
  display: flex;
  flex-direction: column;
  align-items: stretch;
  gap: 0.75rem;
  text-align: left;
}

.public-schedule__entity-row {
  margin: 0;
  font-size: 0.85rem;
  color: #6b7280;
  display: flex;
  align-items: center;
  gap: 0.3rem;
}

.public-schedule__room-hint {
  display: flex;
  flex-direction: column;
  gap: 0.15rem;
}

.public-schedule__room-nav {
  margin: 0;
  padding-left: 1.15rem;
  font-size: 0.8rem;
  color: #9ca3af;
  line-height: 1.35;
}

.public-schedule__room-access {
  width: 1rem;
  height: 1rem;
  flex-shrink: 0;
}

.public-schedule__entity-team {
  color: #c2410c;
  font-weight: 700;
  font-size: 0.85rem;
  padding: 0;
  min-height: 0;
  text-align: left;
}

.public-schedule__entity-map {
  margin-top: 0.15rem;
  min-width: 0;
}

.public-schedule__page-title,
.public-schedule__dummy-title {
  margin: 0;
  display: flex;
  align-items: center;
  gap: 0.45rem;
  font-size: 1.25rem;
  font-weight: 700;
  color: #111827;
}

.public-schedule__page-title-logo,
.public-schedule__dummy-title-logo {
  width: 1.75rem;
  height: 1.75rem;
  flex-shrink: 0;
  object-fit: contain;
}

.public-schedule__card--center .public-schedule__page-title,
.public-schedule__card--center .public-schedule__dummy-title {
  justify-content: center;
  text-align: center;
}

.public-schedule__dummy-body {
  margin: 0;
}

.public-schedule__card--overview {
  gap: 1rem;
  padding: 1.4rem 1rem 1.25rem;
}

.public-schedule__overview-programs {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: 0.75rem 1rem;
}

.public-schedule__overview-program-logo {
  width: 2.5rem;
  height: 2.5rem;
  object-fit: contain;
}

.public-schedule__overview-sponsors-label {
  margin: 0.25rem 0 0;
  font-size: 0.85rem;
  color: #6b7280;
}

.public-schedule__overview-sponsors {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: 0.65rem 1rem;
}

.public-schedule__overview-sponsor {
  display: flex;
  align-items: center;
  justify-content: center;
}

.public-schedule__overview-sponsor--static {
  pointer-events: none;
}

.public-schedule__overview-sponsor img {
  height: 2.4rem;
  max-width: 7rem;
  object-fit: contain;
}

.public-schedule__overview-hint {
  margin: 0.35rem 0 0;
  font-size: 0.95rem;
  line-height: 1.4;
  color: #374151;
  text-align: center;
}

.public-schedule__primary-action {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 0.4rem;
  min-height: 2.75rem;
  padding: 0.6rem 1.25rem;
  border: 0;
  border-radius: 0.75rem;
  background: #c2410c;
  color: #fff;
  font-weight: 800;
  font-size: 0.95rem;
  line-height: 1.25;
  text-align: center;
}

.public-schedule__primary-action:active {
  background: #9a3412;
}

.public-schedule__volunteers {
  border-bottom: 1px solid #f1f5f9;
  background: #f8fafc;
  color: #475569;
  font-size: 0.78rem;
  line-height: 1.3;
}

.public-schedule__volunteers-toggle {
  display: flex;
  align-items: center;
  gap: 0.45rem;
  width: 100%;
  padding: 0.4rem 0.75rem;
  border: 0;
  background: none;
  color: inherit;
  font: inherit;
  text-align: left;
  cursor: pointer;
}

.public-schedule__volunteers-toggle span {
  flex: 1;
  min-width: 0;
}

.public-schedule__volunteers-count {
  flex-shrink: 0;
  min-width: 1.3rem;
  padding: 0.05rem 0.4rem;
  border-radius: 999px;
  background: #e2e8f0;
  text-align: center;
  font-size: 0.7rem;
}

.public-schedule__volunteers-list {
  padding: 0 0.75rem 0.5rem;
}

.public-schedule__volunteers-program {
  margin: 0.4rem 0 0.1rem;
  font-weight: 700;
}

.public-schedule__volunteers-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  width: 100%;
  margin: 0.15rem 0;
  padding: 0.3rem 0;
  border: 0;
  background: none;
  color: inherit;
  font: inherit;
  text-align: left;
  cursor: pointer;
}

.public-schedule__volunteers-row:disabled {
  cursor: default;
}

.public-schedule__volunteers-note {
  margin: 0.4rem 0 0;
  color: #64748b;
}

.public-schedule__past-hint {
  display: flex;
  align-items: center;
  gap: 0.45rem;
  margin: 0;
  padding: 0.4rem 0.75rem;
  border-bottom: 1px solid #f1f5f9;
  background: #fff7ed;
  color: #6b7280;
  font-size: 0.78rem;
  line-height: 1.3;
}

.public-schedule__past-hint .bi {
  color: #c2410c;
  font-size: 0.75rem;
}

.public-schedule__past-hint span {
  flex: 1;
  min-width: 0;
}

.public-schedule__past-hint-btn {
  flex-shrink: 0;
  padding: 0.25rem 0.1rem;
  border: 0;
  background: none;
  color: #c2410c;
  font-weight: 700;
  font-size: inherit;
}

.public-schedule__overview-leave {
  padding: 0;
  border: 0;
  background: none;
  color: #6b7280;
  font-size: 0.8rem;
  line-height: 1.35;
}

.public-schedule__page-actions,
.public-schedule__dummy-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
  justify-content: center;
}

.public-schedule__picker-head {
  align-items: flex-end;
  gap: 0.5rem;
}

.public-schedule__picker-lead {
  flex: 1;
  min-width: 0;
  color: #fff;
}

.public-schedule__picker-path {
  margin: 0 0 0.1rem;
  font-size: 0.72rem;
  line-height: 1.3;
  color: #9ca3af;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.public-schedule__picker-step {
  margin: 0;
  font-size: 0.95rem;
  font-weight: 700;
  line-height: 1.35;
}

.public-schedule__picker-aside {
  margin: 0;
  flex-shrink: 0;
  font-size: 0.88rem;
  line-height: 1.35;
  color: #fff;
  text-align: right;
}

.public-schedule__picker-overview {
  display: inline;
  padding: 0;
  border: 0;
  background: none;
  color: #c2410c;
  font-weight: 700;
  font-size: inherit;
  line-height: inherit;
}

.public-schedule__picker-back {
  border: 0;
  background: transparent;
  padding: 0.15rem 0.1rem 0.15rem 0;
  line-height: 1;
  font-size: 1.15rem;
  color: #fff;
  flex-shrink: 0;
  align-self: center;
}

.public-schedule__card--error {
  color: #b91c1c;
  border: 1px solid #fecaca;
}

.public-schedule__text-action {
  color: #c2410c;
  font-weight: 700;
  font-size: 0.9rem;
  min-height: 2.75rem;
  padding: 0.5rem 0.75rem;
}

.public-schedule__role-btn {
  width: 100%;
  min-height: 3.25rem;
  display: flex;
  align-items: center;
  gap: 0.7rem;
  padding: 0.7rem 1rem 0.7rem 0.75rem;
  text-align: left;
  color: #111827;
  background: transparent;
}

.public-schedule__role-btn:active {
  background: #f3f4f6;
}

.public-schedule__role-accent {
  width: 3px;
  align-self: stretch;
  min-height: 1.5rem;
  margin: 0.15rem 0;
  border-radius: 999px;
  flex-shrink: 0;
}

.public-schedule__role-logo {
  width: 1.75rem;
  height: 1.75rem;
  flex-shrink: 0;
  border-radius: 0.3rem;
  object-fit: contain;
}

.public-schedule__role-name {
  flex: 1;
  font-weight: 700;
  font-size: 1.02rem;
  line-height: 1.25;
}

.public-schedule__role-chevron {
  font-size: 1rem;
  color: #9ca3af;
  flex-shrink: 0;
}

.public-schedule__options {
  background: #f8fafc;
  border-top: 1px solid #eef2f7;
}

.public-schedule__search-wrap {
  padding: 0.55rem 1rem 0.25rem 1.35rem;
}

.public-schedule__search {
  width: 100%;
  min-height: 2.6rem;
  border: 1px solid #e5e7eb;
  border-radius: 0.55rem;
  padding: 0.5rem 0.7rem;
  font-size: 1rem;
  background: #fff;
}

.public-schedule__option-btn {
  width: 100%;
  min-height: 2.9rem;
  display: flex;
  align-items: center;
  gap: 0.7rem;
  padding: 0.7rem 1rem 0.7rem 0.75rem;
  text-align: left;
  font-size: 0.98rem;
  border-top: 1px solid #eef2f7;
  line-height: 1.3;
  color: #1f2937;
}

.public-schedule__option-label {
  flex: 1;
  min-width: 0;
}

.public-schedule__option-section {
  display: flex;
  align-items: center;
  gap: 0.45rem;
  padding: 0.6rem 1rem 0.3rem;
  font-size: 0.7rem;
  font-weight: 800;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  color: #6b7280;
  border-top: 1px solid #eef2f7;
}

.public-schedule__option-section-dot {
  width: 0.45rem;
  height: 0.45rem;
  border-radius: 999px;
  flex-shrink: 0;
}

.public-schedule__option-btn--section {
  border-left: 4px solid var(--section-color);
}

.public-schedule__option-org {
  color: #6b7280;
  font-size: 0.85em;
}

.public-schedule__option-btn:active { background: #fff7ed; }

.public-schedule__empty-filter {
  padding: 0.75rem 1rem 0.75rem 1.35rem;
  font-size: 0.875rem;
  color: #6b7280;
  border-top: 1px solid #eef2f7;
}

.public-schedule__toolbar {
  display: grid;
  grid-template-columns: 1fr auto;
  gap: 0.35rem 0.35rem;
  align-items: center;
  padding: 0.45rem 0.55rem 0.45rem 0.65rem;
  background: #fff;
}

.public-schedule__toolbar-main {
  min-width: 0;
  display: flex;
  align-items: center;
  gap: 0.2rem;
}

.public-schedule__role-chip {
  min-width: 0;
  flex: 1;
  display: flex;
  align-items: center;
  gap: 0.5rem;
  min-height: 2.85rem;
  padding: 0.3rem 0.35rem 0.3rem 0.25rem;
  margin-left: -0.15rem;
  border-radius: 0.7rem;
  border: none;
  background: transparent;
  text-align: left;
  color: #111827;
}

.public-schedule__role-chip:active {
  background: #f3f4f6;
}

.public-schedule__role-chip-logo,
.public-schedule__role-chip-placeholder {
  width: 1.7rem;
  height: 1.7rem;
  flex-shrink: 0;
  object-fit: contain;
  border-radius: 0.3rem;
}

.public-schedule__role-chip-placeholder {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  color: #9ca3af;
  font-size: 1.45rem;
}

.public-schedule__role-chip-text {
  min-width: 0;
  flex: 1;
  display: flex;
  flex-direction: column;
  gap: 0.05rem;
}

.public-schedule__toolbar-event {
  font-size: 0.68rem;
  font-weight: 600;
  color: #6b7280;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.public-schedule__selection-row {
  min-width: 0;
  display: flex;
  align-items: center;
  gap: 0.3rem;
}

.public-schedule__selection {
  min-width: 0;
  font-size: 0.95rem;
  font-weight: 800;
  line-height: 1.2;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.public-schedule__role-chip-chevron {
  flex-shrink: 0;
  font-size: 0.8rem;
  line-height: 1;
  color: var(--accent, #c2410c);
  -webkit-text-stroke: 0.6px currentColor;
}

@media (hover: hover) {
  .public-schedule__role-chip:hover {
    background: #f9fafb;
  }
}

.public-schedule__app-btn {
  flex-shrink: 0;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 2.35rem;
  height: 2.35rem;
  border: none;
  border-radius: 0.65rem;
  background: transparent;
  color: #6b7280;
  font-size: 1.05rem;
}

.public-schedule__app-btn:active {
  background: #f3f4f6;
}

.public-schedule__filter {
  position: relative;
  align-self: center;
}

.public-schedule__days {
  display: flex;
  gap: 0.4rem;
  padding: 0.5rem 0.75rem 0.25rem;
}

.public-schedule__day {
  flex: 1 1 0;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.05rem;
  padding: 0.4rem 0.5rem;
  border: 2px solid color-mix(in srgb, var(--accent, #666) 35%, transparent);
  border-radius: 0.75rem;
  background: transparent;
  color: inherit;
  font: inherit;
  cursor: pointer;
}

.public-schedule__day--active {
  border-color: var(--accent, #666);
  background: var(--accent, #666);
  color: #fff;
}

.public-schedule__day-weekday {
  font-weight: 700;
}

.public-schedule__day-date {
  font-size: 0.85em;
  opacity: 0.9;
}

.public-schedule__role-panel {
  max-height: min(88dvh, 44rem);
}

.public-schedule__role-sheet-body {
  padding-bottom: max(1rem, env(safe-area-inset-bottom, 0px));
}

.public-schedule__filter-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 2.75rem;
  height: 2.75rem;
  margin-right: -0.35rem;
  border-radius: 0.65rem;
  color: #6b7280;
  font-size: 1.15rem;
}

.public-schedule__filter-btn:active {
  background: #f3f4f6;
}

.public-schedule__filter-btn--active {
  color: #c2410c;
}

.public-schedule__filter-menu {
  position: absolute;
  top: calc(100% + 0.25rem);
  right: 0;
  z-index: 40;
  min-width: 13rem;
  padding: 0.35rem;
  border-radius: 0.75rem;
  background: #fff;
  border: 1px solid #e5e7eb;
  box-shadow: 0 8px 24px rgb(0 0 0 / 0.1);
}

.public-schedule__filter-option {
  display: flex;
  align-items: center;
  gap: 0.6rem;
  min-height: 2.75rem;
  padding: 0.35rem 0.65rem;
  border-radius: 0.55rem;
  font-size: 0.92rem;
  font-weight: 600;
  color: #1f2937;
  cursor: pointer;
  user-select: none;
}

.public-schedule__filter-option:active {
  background: #fff7ed;
}

.public-schedule__filter-checkbox {
  width: 1.15rem;
  height: 1.15rem;
  accent-color: #ea580c;
  flex-shrink: 0;
}

/* ─── 1:1 calendar grid (edge-to-edge, flat) ─── */
.public-schedule__calendar {
  background: #fff;
  width: 100%;
}

.public-schedule__timeline {
  position: relative;
  background:
      repeating-linear-gradient(
          to bottom,
          transparent 0,
          transparent calc(30 * var(--ppm, 2px) - 1px),
          #f8fafc calc(30 * var(--ppm, 2px) - 1px),
          #f8fafc calc(30 * var(--ppm, 2px))
      );
}

.public-schedule__hour {
  position: absolute;
  left: 0;
  right: 0;
  height: 0;
  z-index: 1;
  pointer-events: none;
}

.public-schedule__hour-label {
  position: absolute;
  left: 0.15rem;
  top: -0.55rem;
  width: calc(var(--gutter) - 6px);
  text-align: right;
  font-size: 0.7rem;
  font-weight: 750;
  font-variant-numeric: tabular-nums;
  color: #6b7280;
  background: #fff;
  padding: 0.05rem 0;
}

.public-schedule__hour-line {
  position: absolute;
  left: var(--gutter);
  right: 0;
  top: 0;
  border-top: 1px solid #e5e7eb;
}

.public-schedule__now {
  position: absolute;
  left: 0.15rem;
  right: 0;
  z-index: 12;
  display: flex;
  align-items: center;
  pointer-events: none;
  scroll-margin-top: calc(6.5rem + env(safe-area-inset-top, 0px));
}

.public-schedule__now-dot {
  width: 0.6rem;
  height: 0.6rem;
  border-radius: 999px;
  background: #ef4444;
  box-shadow: 0 0 0 3px rgb(239 68 68 / 0.2);
  flex-shrink: 0;
}

.public-schedule__now-line {
  flex: 1;
  height: 2px;
  background: #ef4444;
}

.public-schedule__now-label {
  margin: 0 0.4rem 0 0.3rem;
  font-size: 0.68rem;
  font-weight: 800;
  font-variant-numeric: tabular-nums;
  color: #ef4444;
}

.public-schedule__block {
  position: absolute;
  display: flex;
  align-items: stretch;
  padding: 0;
  border: 1px solid rgb(234 88 12 / 0.22);
  border-radius: 0.35rem;
  background: #fff7ed;
  box-shadow: none;
  overflow: hidden;
  text-align: left;
  color: inherit;
}

.public-schedule__block--band {
  display: block;
  border: 1px dashed #d1d5db;
  background: repeating-linear-gradient(
      -12deg,
      #f8fafc,
      #f8fafc 8px,
      #f1f5f9 8px,
      #f1f5f9 16px
  );
  box-shadow: none;
}

.public-schedule__block--band.public-schedule__block--current {
  border-color: #fdba74;
  background: repeating-linear-gradient(
      -12deg,
      #fff7ed,
      #fff7ed 8px,
      #ffedd5 8px,
      #ffedd5 16px
  );
}

.public-schedule__band-label {
  position: absolute;
  left: 0.5rem;
  right: 0.5rem;
  top: var(--label-top, 50%);
  transform: translateY(-50%);
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.15rem;
  text-align: center;
  pointer-events: none;
}

.public-schedule__band-title {
  font-size: 0.95rem;
  font-weight: 800;
  line-height: 1.25;
  color: #64748b;
  letter-spacing: 0.01em;
  width: 100%;
  min-width: 0;
  text-align: center;
  overflow: hidden;
  display: -webkit-box;
  -webkit-line-clamp: 1;
  -webkit-box-orient: vertical;
}

.public-schedule__band-title--two {
  -webkit-line-clamp: 2;
}

.public-schedule__band-meta {
  font-size: 0.72rem;
  font-weight: 650;
  line-height: 1.22;
  font-variant-numeric: tabular-nums;
  color: #94a3b8;
  width: 100%;
  min-width: 0;
  text-align: center;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.public-schedule__band-room {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 0.2rem;
}

.public-schedule__band-room .bi-geo {
  flex-shrink: 0;
  line-height: 1;
}

.public-schedule__band-room > span {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.public-schedule__band-room .public-schedule__room-access {
  width: 0.85rem;
  height: 0.85rem;
  flex-shrink: 0;
}

.public-schedule__block--narrow .public-schedule__block-title {
  -webkit-line-clamp: 1;
}

.public-schedule__block--narrow .public-schedule__block-title--two {
  -webkit-line-clamp: 2;
}

.public-schedule__block--narrow .public-schedule__block-meta {
  font-size: 0.62rem;
}

.public-schedule__block--past:not(.public-schedule__block--band) {
  opacity: 0.45;
  filter: grayscale(0.2);
}

.public-schedule__block--band.public-schedule__block--past {
  opacity: 0.55;
}

.public-schedule__block--current:not(.public-schedule__block--band) {
  background: #ffedd5;
  border-color: #f97316;
  box-shadow: 0 0 0 2px rgb(249 115 22 / 0.25);
}

.public-schedule__block--selected {
  border-color: var(--accent);
  box-shadow: 0 0 0 2px var(--accent);
  z-index: 15 !important;
}

.public-schedule__block-accent {
  width: 3px;
  flex-shrink: 0;
  background: var(--accent);
}

.public-schedule__block--current .public-schedule__block-accent {
  background: #ef4444;
}

.public-schedule__block-body {
  flex: 1;
  min-width: 0;
  padding: 0.25rem 0.45rem;
  display: flex;
  flex-direction: column;
  justify-content: flex-start;
  gap: 0.05rem;
}

.public-schedule__block-body--tight {
  padding-top: 0;
  padding-bottom: 0;
  justify-content: center;
}

.public-schedule__block-meta {
  display: flex;
  flex-wrap: nowrap;
  min-width: 0;
  gap: 0.25rem 0.4rem;
  font-size: 0.68rem;
  font-weight: 750;
  font-variant-numeric: tabular-nums;
  color: #4b5563;
  line-height: 1.15;
}

.public-schedule__block-meta > span:first-child {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.public-schedule__block-dur {
  flex-shrink: 0;
  white-space: nowrap;
  color: #9a3412;
}

.public-schedule__block-title {
  font-size: 0.72rem;
  font-weight: 800;
  line-height: 1.2;
  overflow: hidden;
  display: -webkit-box;
  -webkit-line-clamp: 1;
  -webkit-box-orient: vertical;
}

.public-schedule__block-title--two {
  -webkit-line-clamp: 2;
}

.public-schedule__block--compact .public-schedule__block-title {
  -webkit-line-clamp: 1;
}

.public-schedule__block-room {
  display: flex;
  align-items: center;
  gap: 0.2rem;
  font-size: 0.68rem;
  color: #6b7280;
  min-width: 0;
}

.public-schedule__block-room .bi-geo {
  flex-shrink: 0;
  line-height: 1;
}

.public-schedule__block-room span {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.public-schedule__block-room .public-schedule__room-access {
  width: 0.85rem;
  height: 0.85rem;
}

/* Fixed to viewport (teleported) — ignores iframe/parent max-width frames */
.public-schedule__sheet {
  position: fixed;
  inset: 0;
  z-index: 2000;
  display: flex;
  flex-direction: column;
  justify-content: flex-end;
  pointer-events: none;
  width: 100vw;
  max-width: 100vw;
}

.public-schedule__qr-overlay {
  position: fixed;
  inset: 0;
  z-index: 60;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 1rem;
}

.public-schedule__qr-panel {
  position: relative;
  z-index: 1;
  width: min(100%, 26rem);
  max-height: 100%;
  overflow: auto;
  background: #fff;
  border-radius: 0.75rem;
  /* The online plan is always light, also when FLOW is set to dark. */
  --color-text: #1f2937;
  --color-text-muted: #6b7280;
  --color-bg-elevated: #fff;
}

.public-schedule__qr-panel :deep(.glass-segment) {
  background: #eef2f7;
}

.public-schedule__qr-panel :deep(.glass-segment__btn--active) {
  background: #fff;
  box-shadow: 0 1px 3px rgb(15 23 42 / 0.2);
}

.public-schedule__sheet-backdrop {
  position: absolute;
  inset: 0;
  border: none;
  padding: 0;
  margin: 0;
  background: rgb(15 23 42 / 0.45);
  pointer-events: auto;
  cursor: pointer;
}

.public-schedule__detail-panel {
  position: relative;
  z-index: 1;
  pointer-events: auto;
  width: 100%;
  max-width: 100%;
  max-height: min(75dvh, 36rem);
  display: flex;
  flex-direction: column;
  border-radius: 0.75rem 0.75rem 0 0;
  background: #fff;
  border: none;
  border-top: 1px solid #e5e7eb;
  box-shadow: 0 -4px 24px rgb(15 23 42 / 0.18);
  overflow: hidden;
  animation: public-schedule-sheet-in 0.18s ease-out;
}

@keyframes public-schedule-sheet-in {
  from { transform: translateY(100%); }
  to { transform: translateY(0); }
}

.public-schedule__sheet-handle {
  width: 2.75rem;
  height: 0.25rem;
  border-radius: 999px;
  background: rgb(255 255 255 / 0.35);
  margin: 0 auto 0.55rem;
  flex-shrink: 0;
}

.public-schedule__detail-panel--current .public-schedule__detail-head {
  background: #1f2937;
}

.public-schedule__detail-head {
  display: flex;
  flex-direction: column;
  padding: 0.45rem 0.85rem 0.75rem;
  background: #111827;
  color: #fff;
  flex-shrink: 0;
  border-radius: 0.75rem 0.75rem 0 0;
  touch-action: none;
  cursor: grab;
  user-select: none;
}

.public-schedule__detail-panel--dragging .public-schedule__detail-head {
  cursor: grabbing;
}

.public-schedule__detail-head-row {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 0.75rem;
}

.public-schedule__detail-body {
  overflow-y: auto;
  -webkit-overflow-scrolling: touch;
  overscroll-behavior: contain;
  touch-action: pan-y;
  flex: 1;
  min-height: 0;
  padding-bottom: max(0.5rem, env(safe-area-inset-bottom, 0px));
}

.public-schedule__detail-kicker {
  display: inline-block;
  margin-bottom: 0.25rem;
  padding: 0.12rem 0.45rem;
  border-radius: 999px;
  background: #ef4444;
  font-size: 0.65rem;
  font-weight: 800;
  letter-spacing: 0.05em;
  text-transform: uppercase;
}

.public-schedule__detail-title {
  font-size: 1.05rem;
  font-weight: 800;
  line-height: 1.25;
}

.public-schedule__detail-time {
  margin-top: 0.25rem;
  font-size: 0.9rem;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  color: rgb(255 255 255 / 0.85);
}

.public-schedule__detail-close {
  width: 2.5rem;
  height: 2.5rem;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border-radius: 0.65rem;
  color: #fff;
  flex-shrink: 0;
}

.public-schedule__detail-close:active {
  background: rgb(255 255 255 / 0.12);
}

.public-schedule__detail-desc {
  padding: 0.75rem 0.9rem 0;
  margin: 0;
  font-size: 0.85rem;
  color: #4b5563;
  line-height: 1.4;
}

.public-schedule__detail-link {
  padding: 0.4rem 0.9rem 0;
  margin: 0;
  font-size: 0.85rem;
}

.public-schedule__detail-link a {
  display: inline-flex;
  align-items: center;
  gap: 0.3rem;
  font-weight: 600;
  color: #c2410c;
  text-decoration: underline;
  text-underline-offset: 2px;
}

.public-schedule__detail-link i {
  font-size: 0.75rem;
}

.public-schedule__detail-room {
  padding: 0.45rem 0.9rem 0;
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: 0.15rem;
}

.public-schedule__activities-caption {
  margin: 0;
  padding: 0.85rem 0.9rem 0.15rem;
  font-size: 0.68rem;
  font-weight: 700;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  color: #6b7280;
}

.public-schedule__activities {
  list-style: none;
  margin: 0;
  padding: 0.25rem 0 0.5rem;
}

.public-schedule__activity {
  display: grid;
  grid-template-columns: 3.25rem minmax(0, 1fr);
  column-gap: 0.75rem;
  padding: 0.55rem 0.9rem;
  border-top: 1px solid #f1f5f9;
}

.public-schedule__activity:first-child {
  border-top: 0;
}

.public-schedule__activity-time {
  display: flex;
  flex-direction: column;
  padding-top: 0.55rem;
  font-size: 0.95rem;
  font-weight: 800;
  font-variant-numeric: tabular-nums;
  line-height: 1.15;
  color: #0f172a;
}

.public-schedule__activity-end {
  margin-top: 0.1rem;
  font-size: 0.7rem;
  font-weight: 600;
  color: #94a3b8;
}

.public-schedule__activity-main {
  min-width: 0;
  display: grid;
  grid-template-columns: minmax(0, max-content) minmax(0, 1fr);
  column-gap: 0.85rem;
  align-items: center;
}

.public-schedule__activity-name {
  grid-column: 1 / -1;
  padding-top: 0.55rem;
  font-weight: 700;
  font-size: 0.95rem;
  line-height: 1.3;
  min-width: 0;
}

.public-schedule__pairing {
  display: contents;
}

.public-schedule__pairing-place {
  max-width: 8rem;
  min-height: 2.5rem;
  padding: 0;
  border: 0;
  background: none;
  color: #64748b;
  font-size: 0.7rem;
  font-weight: 700;
  letter-spacing: 0.05em;
  text-transform: uppercase;
  text-align: left;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.public-schedule__pairing-team {
  flex: 1;
  min-width: 0;
  display: flex;
  align-items: center;
  gap: 0.35rem;
  min-height: 2.5rem;
  padding: 0;
  border: 0;
  background: none;
  color: #0f172a;
  font-size: 0.95rem;
  font-weight: 650;
  line-height: 1.25;
  text-align: left;
}

.public-schedule__pairing-team-name {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.public-schedule__pairing-team .bi {
  flex-shrink: 0;
  font-size: 0.7rem;
  color: #cbd5e1;
}

.public-schedule__pairing-team--own {
  font-weight: 800;
  color: #c2410c;
}

.public-schedule__pairing-own {
  flex-shrink: 0;
  padding: 0.1rem 0.45rem;
  border-radius: 999px;
  background: #ffedd5;
  font-size: 0.7rem;
  font-weight: 700;
}

.public-schedule__block-own {
  flex-shrink: 0;
  font-weight: 800;
  color: #c2410c;
  white-space: nowrap;
}

.public-schedule__pairing-place:active,
.public-schedule__pairing-team:active {
  color: #c2410c;
}

.public-schedule__pairing-empty {
  color: #cbd5e1;
}

.public-schedule__pairing-team--static {
  cursor: default;
}

.public-schedule__volunteer-tag {
  display: inline-block;
  margin-left: 0.4rem;
  padding: 0.05rem 0.4rem;
  border-radius: 999px;
  background: #e2e8f0;
  color: #475569;
  font-size: 0.7rem;
  font-weight: 600;
  line-height: 1.4;
  vertical-align: middle;
  white-space: nowrap;
}

</style>
