<script setup>
import {qualificationText} from '@/utils/qualification'
import {ref, computed, onMounted} from 'vue'
import {useRoute, useRouter} from 'vue-router'
import axios from 'axios'
import ProgramLogo from '@/components/atoms/ProgramLogo.vue'
import ProgramOfficialName from '@/components/atoms/ProgramOfficialName.vue'
import {imageUrl} from '@/utils/images'
import {eventPrograms, programDisplayName, resolveProgramRef} from '@/utils/eventPrograms'
import {getEventTitleLong, eventDateRange} from '@/utils/eventTitle'
import {formatBerlinDateTimeFromUtc, formatBerlinTimeOnly, parseBerlinWallTime} from '@/utils/dateTimeFormat'
import EventMap from '@/components/molecules/EventMap.vue'
import PublicSchedule from '@/components/PublicSchedule.vue'
import ScorPublished from '@/components/scor/ScorPublished.vue'
import Spinner from '@/components/atoms/Spinner.vue'
import {logOneLinkAccess} from '@/utils/usageCapture'
import {EXPLORE_GROUP_COLOR} from '@/utils/exploreGroups'

const route = useRoute()
const router = useRouter()
const event = ref(null)
const scheduleInfo = ref(null)
const loading = ref(true)
const error = ref(null)
const publicPlanId = ref(null)
const eventLogos = ref([])
const publishedResults = ref(null)
const contaoResultLinks = ref([])


const headingTitle = computed(() => getEventTitleLong(event.value) || event.value?.name || 'Veranstaltung')
const headingDate = computed(() => eventDateRange(event.value))

const heroTitle = computed(() => {
  const parts = [headingTitle.value]
  if (headingDate.value) parts.push(headingDate.value)
  return parts.join(' · ')
})

function resultsLabel(firstProgram) {
  const name = programDisplayName(resolveProgramRef(event.value, firstProgram))
  return name ? `Ergebnisse ${name}` : 'Ergebnisse'
}

const loadEvent = async () => {
  try {
    loading.value = true
    error.value = null

    const eventResponse = await axios.get(`/events/slug/${route.params.slug}`, {
      params: route.params.year ? {year: route.params.year} : {},
    })
    event.value = eventResponse.data

    // Old slug: the event was found through its history, so the address bar moves on
    // to the current one. Printed QR codes keep working.
    if (eventResponse.data.redirect_to) {
      void router.replace({path: eventResponse.data.redirect_to, query: route.query})
    }

    logOneLinkAccess(event.value.id)

    const previewLevel = previewLevelFromQuery()
    const scheduleResponse = await axios.get(`/publish/public-information/${event.value.id}`, {
      params: previewLevel == null ? {} : {level: previewLevel},
    })
    scheduleInfo.value = scheduleResponse.data

    if (scheduleInfo.value?.level === 4) {
      try {
        const planResponse = await axios.get(`/plans/public/${event.value.id}`)
        publicPlanId.value = planResponse.data.id
      } catch (planError) {
        console.error('Error fetching plan ID:', planError)
        publicPlanId.value = null
      }
    }

    try {
      const logosResponse = await axios.get(`/events/${event.value.id}/logos`)
      eventLogos.value = logosResponse.data
    } catch (logoError) {
      console.error('Error fetching logos:', logoError)
      eventLogos.value = []
    }

    try {
      const resultsResponse = await axios.get(`/scor/public/results/${event.value.id}`)
      publishedResults.value = resultsResponse.data
    } catch {
      publishedResults.value = null
    }

    try {
      const linksResponse = await axios.get(`/contao/public/results-links/${event.value.id}`)
      contaoResultLinks.value = Array.isArray(linksResponse.data) ? linksResponse.data : []
    } catch {
      contaoResultLinks.value = []
    }
  } catch (err) {
    console.error('Error loading event:', err)
    error.value = err.response?.data?.error || 'Fehler beim Laden der Veranstaltung'
  } finally {
    loading.value = false
  }
}

const formatDateOnly = (dateString, daysToAdd = 0) => {
  if (!dateString) return ''
  const date = new Date(dateString)
  if (daysToAdd > 0) {
    date.setDate(date.getDate() + daysToAdd)
  }
  return date.toLocaleDateString('de-DE', {
    weekday: 'long',
    year: 'numeric',
    month: 'long',
    day: 'numeric'
  })
}

function mapTimelineItems(items) {
  if (!Array.isArray(items) || items.length === 0) return []
  return items.map(item => {
    const timestamp = parseBerlinWallTime(item.value) ?? 0
    return {
      time: formatBerlinTimeOnly(item.value),
      timeDisplay: formatBerlinTimeOnly(item.value),
      label: item.label || '',
      joint: item.joint === true,
      timestamp,
      description: item.description || null
    }
  }).sort((a, b) => a.timestamp - b.timestamp)
}

const planLanes = computed(() => {
  const lanes = scheduleInfo.value?.plan?.lanes
  return Array.isArray(lanes) ? lanes : []
})

const planLastChangeDisplay = computed(() => {
  const raw = scheduleInfo.value?.plan?.last_change
  return raw ? formatBerlinDateTimeFromUtc(raw) : ''
})

function laneColor(lane) {
  if (!lane?.color_hex) return 'var(--color-accent)'
  return `#${lane.color_hex}`
}

function laneProgramRef(lane) {
  return resolveProgramRef(event.value, lane.program_id)
}

const isMultiDay = computed(() => Number(scheduleInfo.value?.days ?? 1) > 1)

function dayHeading(timestamp) {
  return new Intl.DateTimeFormat('de-DE', {
    timeZone: 'Europe/Berlin',
    weekday: 'long',
    day: 'numeric',
    month: 'long',
  }).format(new Date(timestamp))
}

function dayKey(timestamp) {
  return new Intl.DateTimeFormat('en-CA', {timeZone: 'Europe/Berlin'}).format(new Date(timestamp))
}

/** Several event days: the first time of each day carries the day heading. */
function laneTimelineItems(lane) {
  const items = mapTimelineItems(lane?.times)
  if (!isMultiDay.value) return items
  let lastDay = null
  return items.map(item => {
    const day = dayKey(item.timestamp)
    const heading = day === lastDay ? null : dayHeading(item.timestamp)
    lastDay = day
    return {...item, dayHeading: heading}
  })
}

/** With two Explore groups the teams come in two parts, morning first; teams without a half day come last. */
function teamRows(lane) {
  const teams = Array.isArray(lane?.teams) ? lane.teams : []
  const rank = (team) => (team.group === 'Vormittag' ? 0 : team.group === 'Nachmittag' ? 1 : 2)
  if (!teams.some((team) => team.group)) return teams
  return teams.map((team, index) => ({team, index})).sort((a, b) => rank(a.team) - rank(b.team) || a.index - b.index).map((row) => row.team)
}

function groupColor(group) {
  return group === 'Vormittag' ? EXPLORE_GROUP_COLOR[1] : EXPLORE_GROUP_COLOR[2]
}

function teamMeta(team) {
  return [team?.ref, team?.organization, team?.location].filter(Boolean).join(' · ')
}

function laneCapacity(lane) {
  const cap = Number(lane?.capacity)
  return Number.isFinite(cap) && cap > 0 ? cap : 0
}

function laneFill(lane) {
  const cap = laneCapacity(lane)
  if (cap <= 0) return '0%'
  const n = Array.isArray(lane?.teams) ? lane.teams.length : 0
  return `${Math.min(100, (n / cap) * 100)}%`
}

function previewLevelFromQuery() {
  const raw = route.query.preview_level
  const value = Array.isArray(raw) ? raw[0] : raw
  const level = Number(value)
  if (!Number.isInteger(level) || level < 1 || level > 4) return null
  return level
}

const publicationLevel = computed(() => Number(scheduleInfo.value?.level ?? 1))

const showPlaceholderBox = computed(() => publicationLevel.value < 3)

const showImportantTimes = computed(() => publicationLevel.value >= 3 && publicationLevel.value < 4)

const showSpringboard = computed(() => publicationLevel.value >= 4)

const springboardLaneColors = computed(() => {
  const fromPrograms = eventPrograms(event.value)
    .map((program) => {
      const hex = program.color_hex ? String(program.color_hex).replace(/^#/, '') : ''
      return hex ? `#${hex}` : ''
    })
    .filter(Boolean)
  const colors = [...fromPrograms]
  for (const fallback of ['var(--color-accent)', '#2563eb', '#16a34a']) {
    if (colors.length >= 3) break
    colors.push(fallback)
  }
  return colors.slice(0, 3)
})

const zeitplanQueryOn = computed(() => {
  const raw = route.query.zeitplan
  const value = Array.isArray(raw) ? raw[0] : raw
  return value === '1' || value === 'true' || value === 'yes'
})

const showOnlineZeitplan = computed(() =>
  !loading.value
  && !error.value
  && event.value
  && showSpringboard.value
  && !!publicPlanId.value
  && zeitplanQueryOn.value
)

function queryAsStrings() {
  const query = {}
  for (const [key, raw] of Object.entries(route.query)) {
    const value = Array.isArray(raw) ? raw[0] : raw
    if (value) query[key] = value
  }
  return query
}

function openOnlineZeitplan() {
  if (!publicPlanId.value) return
  const query = queryAsStrings()
  query.zeitplan = '1'
  void router.replace({query})
}

function exitOnlineZeitplan() {
  const query = queryAsStrings()
  delete query.zeitplan
  delete query.role
  delete query.team
  delete query.lane
  delete query.table
  delete query.expired
  void router.replace({query})
}

const ergebnisseQueryOn = computed(() => {
  const raw = route.query.ergebnisse
  const value = Array.isArray(raw) ? raw[0] : raw
  return value === '1' || value === 'true' || value === 'yes'
})

const showResults = computed(() =>
  !loading.value
  && !error.value
  && event.value
  && !!publishedResults.value
  && ergebnisseQueryOn.value
)

function openResults() {
  const query = queryAsStrings()
  query.ergebnisse = '1'
  void router.replace({query})
  window.scrollTo({top: 0})
}

function exitResults() {
  const query = queryAsStrings()
  delete query.ergebnisse
  void router.replace({query})
}

const teamLanes = computed(() => {
  const lanes = scheduleInfo.value?.teams?.lanes
  return Array.isArray(lanes) ? lanes : []
})

const hasTeamsSection = computed(() => teamLanes.value.length > 0)

/** "2 Plätze für Qualifikation Deutschland - Aachen" per program that sends teams on. */
const qualificationRows = computed(() => {
  const rows = scheduleInfo.value?.qualification
  if (!Array.isArray(rows)) return []
  return rows
    .map((row) => {
      const hex = String(row?.color_hex || '').replace(/^#/, '')
      return {
        program_id: row?.program_id,
        name: row?.name || '',
        color: hex ? `#${hex}` : '',
        text: qualificationText(row),
      }
    })
    .filter((row) => row.text)
})

const helperSearch = computed(() => scheduleInfo.value?.helper_search ?? null)

const showHelperSearchSection = computed(() => !!scheduleInfo.value && !!helperSearch.value)

function contactEmail(contact) {
  if (!contact || typeof contact !== 'object') return ''
  const raw = contact.contact_email ?? contact.email ?? contact.mail ?? ''
  return typeof raw === 'string' ? raw.trim() : ''
}

const helperInquiryEmail = computed(() => {
  const contacts = scheduleInfo.value?.contact
  if (Array.isArray(contacts)) {
    for (const contact of contacts) {
      const email = contactEmail(contact)
      if (email) return email
    }
    return ''
  }
  return contactEmail(contacts)
})

const helperInquiryMailto = computed(() => {
  const email = helperInquiryEmail.value
  if (!email) return ''
  const name = getEventTitleLong(event.value) || event.value?.name || 'Veranstaltung'
  return `mailto:${email}?subject=${encodeURIComponent(`Anfrage Helfer:in für ${name}`)}`
})

const volunteerDataEntry = computed(() => scheduleInfo.value?.volunteer_data_entry ?? null)

const showVolunteerDataEntrySection = computed(() =>
  !!scheduleInfo.value && !!volunteerDataEntry.value?.enabled
)

const teamDataEntry = computed(() => scheduleInfo.value?.team_data_entry ?? null)

const showTeamDataEntrySection = computed(() =>
  !!scheduleInfo.value && !!teamDataEntry.value?.enabled
)

function appUrl(app, path) {
  const host = window.location.hostname
  const tier = host.startsWith('dev.') || host === 'localhost' || host === '127.0.0.1'
    ? 'dev.'
    : host.startsWith('test.')
      ? 'test.'
      : ''
  const slug = encodeURIComponent(String(route.params.slug ?? ''))
  return `https://${tier}${app}.hands-on-technology.org/${path}/${slug}`
}

function entryUrl(app) {
  return appUrl(app, 'eintragen')
}

/** HERO page that opens the inquiry to the RP; with a role, for that role right away. */
function helperApplyUrl(role = '') {
  const url = appUrl('hero', 'mithelfen')
  return role ? `${url}?rolle=${encodeURIComponent(role)}` : url
}

const helperSearchHasOpenRoles = computed(() =>
  (helperSearch.value?.scopes ?? []).some((scope) => (scope?.roles ?? []).length > 0)
)

const helperSearchPrimaryScopes = computed(() => {
  const scopes = helperSearch.value?.scopes
  if (!Array.isArray(scopes)) return []
  const byKey = new Map(scopes.map((s) => [s.key, s]))
  return ['cross', 'local'].map((key) => byKey.get(key)).filter(Boolean)
})

const helperSearchProgramScopes = computed(() => {
  const scopes = helperSearch.value?.scopes
  if (!Array.isArray(scopes)) return []
  return scopes.filter((s) => typeof s.key === 'string' && s.key.startsWith('program:'))
})

function helperScopeColor(scope) {
  if (scope?.color_hex) return `#${scope.color_hex}`
  return 'var(--color-accent)'
}

function helperScopeProgramRef(scope) {
  if (!scope?.program_id) return null
  return resolveProgramRef(event.value, scope.program_id)
}

const exploreProgram = computed(() => resolveProgramRef(event.value, 'EXPLORE'))
const challengeProgram = computed(() => resolveProgramRef(event.value, 'CHALLENGE'))

const errorFooterPrograms = computed(() => {
  const programs = eventPrograms(event.value)
  if (programs.length > 0) return programs
  return [exploreProgram.value, challengeProgram.value].filter(Boolean)
})

onMounted(async () => {
  await loadEvent()
})
</script>

<template>
  <div
      class="pe"
      :class="showOnlineZeitplan ? 'pe--schedule' : 'pe--page'"
  >
    <!-- Loading -->
    <div v-if="loading" class="pe-state">
      <div class="pe-state__card glass-card liquid-surface-inner">
        <Spinner size="lg"/>
        <p class="pe-state__text">Veranstaltung wird geladen…</p>
      </div>
    </div>

    <!-- Error -->
    <div v-else-if="error" class="pe-state">
      <div class="pe-state__card glass-card liquid-surface-inner pe-state__card--wide">
        <div class="pe-error-badge">
          <i class="bi bi-search" aria-hidden="true"/>
        </div>
        <h1 class="pe-error-title">
          {{ error === 'Plan nicht gefunden' ? 'Zeitplan nicht gefunden' : 'Event nicht gefunden' }}
        </h1>
        <p class="pe-muted">
          Für diese Adresse konnte
          {{ error === 'Plan nicht gefunden' ? 'kein Zeitplan' : 'kein Event' }} gefunden werden.
          Die Adresse noch einmal prüfen.
        </p>
        <div class="pe-slug glass-chip liquid-surface-inner">
          <span class="pe-slug__label">Aufgerufene Adresse</span>
          <code class="pe-slug__value">{{ route.params.slug || 'N/A' }}</code>
        </div>
        <div class="pe-error-logos">
          <ProgramLogo
              v-for="program in errorFooterPrograms"
              :key="program.first_program ?? program.name"
              :event="event"
              :program="program"
              class="pe-error-logos__img"
          />
        </div>
      </div>
    </div>

    <!-- DB level 4 + ?zeitplan=1: interactive schedule -->
    <div v-else-if="showOnlineZeitplan" class="pe-schedule">
      <PublicSchedule :plan-id="publicPlanId" embedded @exit="exitOnlineZeitplan"/>
    </div>

    <!-- Released SCORE results + ?ergebnisse=1 -->
    <div v-else-if="showResults" class="pe-content">
      <ScorPublished :event-id="event.id" :payload="publishedResults" :title="heroTitle" embedded @exit="exitResults"/>
    </div>

    <!-- Public landing (all publication levels) -->
    <div v-else-if="event" class="pe-content">
      <header class="pe-hero glass-card liquid-surface-inner">
        <img
            :src="imageUrl('/flow/hot+fll.png')"
            alt="FLOW Logo"
            class="pe-hero__logo"
        />
        <h1 class="pe-hero__title">{{ heroTitle }}</h1>
      </header>

      <section v-if="publishedResults" class="pe-springboard-card glass-card liquid-surface-inner">
        <button type="button" class="pe-springboard pe-springboard--plain" @click="openResults">
          <span class="pe-springboard__icon" aria-hidden="true">
            <i class="bi bi-trophy"/>
          </span>
          <span class="pe-springboard__copy">
            <span class="pe-springboard__kicker">Jetzt öffnen</span>
            <h2 class="pe-springboard__title">{{ resultsLabel(8) }}</h2>
          </span>
          <span class="pe-springboard__go" aria-hidden="true">
            <i class="bi bi-arrow-right"/>
          </span>
        </button>
      </section>

      <section
          v-for="link in contaoResultLinks"
          :key="link.url"
          class="pe-springboard-card glass-card liquid-surface-inner"
      >
        <a class="pe-springboard pe-springboard--plain" :href="link.url" target="_blank" rel="noopener noreferrer">
          <span class="pe-springboard__icon" aria-hidden="true">
            <i class="bi bi-trophy"/>
          </span>
          <span class="pe-springboard__copy">
            <span class="pe-springboard__kicker">Öffnet in neuem Tab</span>
            <h2 class="pe-springboard__title">{{ resultsLabel(link.first_program) }}</h2>
          </span>
          <span class="pe-springboard__go" aria-hidden="true">
            <i class="bi bi-box-arrow-up-right"/>
          </span>
        </a>
      </section>

      <!-- First box: placeholder / Wichtige Zeiten / springboard -->
      <section
          v-if="showPlaceholderBox || showImportantTimes"
          class="glass-card liquid-surface-inner pe-section"
      >
        <template v-if="showPlaceholderBox">
          <h2 class="glass-card__title">Zeitplan</h2>
          <p class="pe-muted">
            Der Zeitplan wurde noch nicht veröffentlicht. Sobald er veröffentlicht wird, erscheint er hier. Für weitere Informationen bitte direkt den Veranstalter kontaktieren.
          </p>
        </template>

        <template v-else>
          <h2 class="glass-card__title">Wichtige Zeiten</h2>
          <p v-if="planLastChangeDisplay" class="pe-muted pe-times-stand">
            Stand {{ planLastChangeDisplay }}
          </p>

          <div
              v-if="planLanes.length > 0"
              class="pe-lane-grid"
              :style="{ '--pe-lane-count': planLanes.length }"
          >
            <article
                v-for="lane in planLanes"
                :key="lane.program_id"
                class="pe-lane glass-stack-card"
                :style="{ '--pe-program': laneColor(lane) }"
            >
              <header class="pe-lane__head">
                <ProgramLogo
                    v-if="laneProgramRef(lane)"
                    :event="event"
                    :program="laneProgramRef(lane)"
                    size="md"
                    class="pe-lane__logo"
                />
                <h3 class="pe-lane__title">
                  <ProgramOfficialName :html="lane.official_name || lane.name"/>
                </h3>
              </header>

              <ol class="pe-lane-list">
                <template
                    v-for="(item, index) in laneTimelineItems(lane)"
                    :key="`${lane.program_id}-${index}`"
                >
                  <li v-if="item.dayHeading" class="pe-lane-day">{{ item.dayHeading }}</li>
                  <li class="pe-lane-item">
                    <time class="pe-lane-item__key">{{ item.timeDisplay }}</time>
                    <span class="pe-lane-item__body">
                      <span class="pe-lane-item__label">{{ item.label }}</span>
                      <span v-if="item.description" class="pe-lane-item__meta">{{ item.description }}</span>
                    </span>
                  </li>
                </template>
              </ol>
            </article>
          </div>

          <p v-else class="pe-muted">
            Der Zeitplan wurde noch nicht veröffentlicht. Sobald er veröffentlicht wird, erscheint er hier. Für weitere Informationen bitte direkt den Veranstalter kontaktieren.
          </p>
        </template>

      </section>

      <section
          v-else-if="showSpringboard"
          class="pe-springboard-card glass-card liquid-surface-inner"
      >
        <button
            type="button"
            class="pe-springboard"
            :disabled="!publicPlanId"
            @click="openOnlineZeitplan"
        >
          <span class="pe-springboard__icon" aria-hidden="true">
            <i class="bi bi-calendar3-week"/>
          </span>
          <span class="pe-springboard__copy">
            <span class="pe-springboard__kicker">Jetzt öffnen</span>
            <h2 class="pe-springboard__title">Online-Zeitplan mit allen Details</h2>
          </span>
          <span class="pe-springboard__go" aria-hidden="true">
            <i class="bi bi-arrow-right"/>
          </span>
          <span class="pe-springboard__lanes" aria-hidden="true">
            <span
                v-for="(color, index) in springboardLaneColors"
                :key="index"
                class="pe-springboard__lane"
                :style="{ '--pe-lane': color }"
            >
              <span class="pe-springboard__block"/>
              <span class="pe-springboard__block"/>
              <span class="pe-springboard__block"/>
            </span>
          </span>
        </button>
      </section>

      <!-- Allgemeine Infos -->
      <section v-if="scheduleInfo" class="glass-card liquid-surface-inner pe-section">
        <h2 class="glass-card__title">Allgemeine Infos</h2>
        <div class="pe-info-grid">
          <div class="pe-info-block">
            <h3 class="pe-info-block__title">
              <i class="bi bi-pin-map-fill" aria-hidden="true"/>
              Datum & Ort
            </h3>
            <p class="pe-info-block__text">{{ formatDateOnly(scheduleInfo.date) }}</p>
            <p v-if="scheduleInfo.days > 1" class="pe-info-block__text">
              bis {{ formatDateOnly(scheduleInfo.date, scheduleInfo.days - 1) }}
            </p>
            <div v-if="scheduleInfo.address" class="pe-map">
              <EventMap
                  :address="scheduleInfo.address"
                  :country="scheduleInfo.country || ''"
                  :event-id="event.id"
                  :event-name="getEventTitleLong(event)"
                  :show-q-r-code="true"
              />
            </div>
          </div>

          <div v-if="scheduleInfo.contact?.length || qualificationRows.length" class="pe-info-stack">
            <div v-if="scheduleInfo.contact?.length" class="pe-info-block">
              <h3 class="pe-info-block__title">
                <i class="bi bi-envelope" aria-hidden="true"/>
                Kontakt
              </h3>
              <div class="pe-contacts">
                <div
                    v-for="(contact, index) in scheduleInfo.contact"
                    :key="index"
                    class="pe-contact glass-chip liquid-surface-inner"
                >
                  <div class="pe-contact__name">{{ contact.contact }}</div>
                  <a
                      v-if="contact.contact_email"
                      class="pe-contact__email"
                      :href="`mailto:${contact.contact_email}`"
                  >{{ contact.contact_email }}</a>
                  <div v-if="contact.contact_infos" class="pe-contact__meta">{{ contact.contact_infos }}</div>
                </div>
              </div>
            </div>

            <div v-if="qualificationRows.length" class="pe-info-block">
              <h3 class="pe-info-block__title">
                <i class="bi bi-trophy" aria-hidden="true"/>
                Qualifikation
              </h3>
              <ul class="pe-quali">
                <li v-for="row in qualificationRows" :key="row.program_id" class="pe-quali__row">
                  <span v-if="row.name" class="pe-quali__program" :style="{'--quali-color': row.color}">{{ row.name }}</span>
                  <span class="pe-quali__text">{{ row.text }}</span>
                </li>
              </ul>
            </div>
          </div>
        </div>
      </section>

      <!-- Dateneingabe für Helfer:innen -->
      <section
          v-if="showVolunteerDataEntrySection"
          class="glass-card liquid-surface-inner pe-section"
      >
        <h2 class="glass-card__title">Helfer:innen</h2>
        <p class="pe-muted pe-volunteer-form-intro">
          Helfer:in? Daten für diese Veranstaltung in HERO eintragen.
        </p>
        <a class="glass-btn-accent pe-entry-link" :href="entryUrl('hero')">Daten eintragen</a>
      </section>

      <!-- Dateneingabe für Coaches -->
      <section
          v-if="showTeamDataEntrySection"
          class="glass-card liquid-surface-inner pe-section"
      >
        <h2 class="glass-card__title">Coaches</h2>
        <p class="pe-muted pe-volunteer-form-intro">
          Coach? Daten für diese Veranstaltung in JOIN eintragen.
        </p>
        <a class="glass-btn-accent pe-entry-link" :href="entryUrl('join')">Daten eintragen</a>
      </section>

      <!-- Suche nach Helfer:innen -->
      <section
          v-if="showHelperSearchSection"
          class="glass-card liquid-surface-inner pe-section"
      >
        <h2 class="glass-card__title">Suche nach Helfer:innen</h2>

        <div
            class="pe-lane-grid"
            :style="{ '--pe-lane-count': Math.max(helperSearchPrimaryScopes.length, 1) }"
        >
          <article
              v-for="scope in helperSearchPrimaryScopes"
              :key="scope.key"
              class="pe-lane glass-stack-card"
              :style="{ '--pe-program': helperScopeColor(scope) }"
          >
            <header class="pe-lane__head">
              <i
                  v-if="scope.key === 'cross'"
                  class="bi bi-intersect pe-lane__logo pe-helper-scope-icon"
                  aria-hidden="true"
              />
              <i
                  v-else-if="scope.key === 'local'"
                  class="bi bi-star pe-lane__logo pe-helper-scope-icon"
                  aria-hidden="true"
              />
              <h3 class="pe-lane__title">
                <ProgramOfficialName :html="scope.label"/>
              </h3>
            </header>
            <ol v-if="scope.roles?.length" class="pe-lane-list">
              <li
                  v-for="(role, index) in scope.roles"
                  :key="`${scope.key}-${index}`"
                  class="pe-lane-item"
              >
                <a
                    class="pe-lane-item__body pe-helper-role"
                    :href="helperApplyUrl(role)"
                    target="_top"
                    :title="`Als ${role} melden`"
                >
                  <span class="pe-lane-item__label">{{ role }}</span>
                  <i class="bi bi-arrow-right-short pe-helper-role__arrow" aria-hidden="true"/>
                </a>
              </li>
            </ol>
            <p v-else class="pe-muted pe-helper-scope-empty">
              <i class="bi bi-check-circle-fill pe-helper-scope-empty__icon" aria-hidden="true"/>
              Alle Rollen besetzt
            </p>
          </article>
        </div>

        <div
            v-if="helperSearchProgramScopes.length"
            class="pe-lane-grid pe-helper-programs"
            :style="{ '--pe-lane-count': helperSearchProgramScopes.length }"
        >
          <article
              v-for="scope in helperSearchProgramScopes"
              :key="scope.key"
              class="pe-lane glass-stack-card"
              :style="{ '--pe-program': helperScopeColor(scope) }"
          >
            <header class="pe-lane__head">
              <ProgramLogo
                  v-if="helperScopeProgramRef(scope)"
                  :event="event"
                  :program="helperScopeProgramRef(scope)"
                  size="md"
                  class="pe-lane__logo"
              />
              <h3 class="pe-lane__title">
                <ProgramOfficialName :html="scope.label"/>
              </h3>
            </header>
            <ol v-if="scope.roles?.length" class="pe-lane-list">
              <li
                  v-for="(role, index) in scope.roles"
                  :key="`${scope.key}-${index}`"
                  class="pe-lane-item"
              >
                <a
                    class="pe-lane-item__body pe-helper-role"
                    :href="helperApplyUrl(role)"
                    target="_top"
                    :title="`Als ${role} melden`"
                >
                  <span class="pe-lane-item__label">{{ role }}</span>
                  <i class="bi bi-arrow-right-short pe-helper-role__arrow" aria-hidden="true"/>
                </a>
              </li>
            </ol>
            <p v-else class="pe-muted pe-helper-scope-empty">
              <i class="bi bi-check-circle-fill pe-helper-scope-empty__icon" aria-hidden="true"/>
              Alle Rollen besetzt
            </p>
          </article>
        </div>

        <div v-if="helperSearchHasOpenRoles" class="pe-helper-actions">
          <a class="glass-btn-accent pe-entry-link" :href="helperApplyUrl()" target="_top">Als Helfer:in melden</a>
          <span class="pe-muted">Rolle anklicken oder hier melden – die Anfrage geht über HERO an den Regionalpartner.</span>
        </div>
        <a
            v-if="helperInquiryMailto"
            class="pe-helper-cta"
            :href="helperInquiryMailto"
        >{{ helperSearchHasOpenRoles ? 'Fragen? Gerne per E-Mail.' : 'Bei Interesse bitte per E-Mail melden.' }}</a>
      </section>

      <!-- Teams -->
      <section
          v-if="scheduleInfo && hasTeamsSection"
          class="glass-card liquid-surface-inner pe-section"
      >
        <h2 class="glass-card__title">Angemeldete Teams</h2>

        <div
            class="pe-lane-grid"
            :style="{ '--pe-lane-count': teamLanes.length }"
        >
          <article
              v-for="lane in teamLanes"
              :key="lane.program_id"
              class="pe-lane glass-stack-card"
              :style="{ '--pe-program': laneColor(lane) }"
          >
            <header class="pe-lane__head">
              <ProgramLogo
                  v-if="laneProgramRef(lane)"
                  :event="event"
                  :program="laneProgramRef(lane)"
                  size="md"
                  class="pe-lane__logo"
              />
              <h3 class="pe-lane__title">
                <ProgramOfficialName :html="lane.official_name || lane.name"/>
              </h3>
              <span
                  v-if="laneCapacity(lane)"
                  class="pe-lane__cap"
                  :aria-label="`${lane.teams.length} von ${laneCapacity(lane)} Plätzen`"
              >
                {{ lane.teams.length }} von {{ laneCapacity(lane) }}
              </span>
            </header>
            <div
                v-if="laneCapacity(lane)"
                class="pe-lane__bar"
                aria-hidden="true"
            >
              <span class="pe-lane__bar-fill" :style="{ width: laneFill(lane) }"/>
            </div>

            <ol class="pe-lane-list">
              <template
                  v-for="(team, index) in teamRows(lane)"
                  :key="`${lane.program_id}-${team.ref ?? index}`"
              >
              <li v-if="team.group && team.group !== teamRows(lane)[index - 1]?.group" class="pe-lane-group">
                <span class="pe-lane-group__dot" :style="{background: groupColor(team.group)}" aria-hidden="true"/>
                {{ team.group }}
              </li>
              <li
                  class="pe-lane-item"
                  :class="{'pe-lane-item--group': team.group}"
                  :style="team.group ? {'--pe-group-color': groupColor(team.group)} : undefined"
              >
                <!--<span class="pe-lane-item__key">{{ team.name || '–' }}</span>-->
                <span class="pe-lane-item__body">
                  <span class="pe-lane-item__label">{{ team.name }}</span>
                  <span v-if="team.organization || team.location" class="pe-lane-item__meta">{{ teamMeta(team) }}</span>
                </span>
              </li>
              </template>
            </ol>
          </article>
        </div>
      </section>

      <!-- Logos -->
      <footer v-if="eventLogos.length > 0" class="pe-logos glass-card liquid-surface-inner">
        <div class="pe-logos__grid">
          <a
              v-for="logo in eventLogos"
              :key="logo.id"
              :href="logo.link || undefined"
              :rel="logo.link ? 'noopener noreferrer' : undefined"
              :target="logo.link ? '_blank' : undefined"
              class="pe-logos__item"
              :class="{ 'pe-logos__item--static': !logo.link }"
              @click="!logo.link && $event.preventDefault()"
          >
            <img :alt="logo.title || 'Logo'" :src="logo.url"/>
          </a>
        </div>
      </footer>
    </div>
  </div>
</template>

<style scoped>
.pe--page {
  min-height: 100dvh;
  color: var(--color-text);
}

.pe--schedule {
  width: 100%;
  height: 100dvh;
  overflow: hidden;
  background: #fff;
}

.pe-schedule {
  width: 100%;
  height: 100%;
}

.pe-content {
  max-width: 72rem;
  margin: 0 auto;
  padding: 1.25rem 1rem 2.5rem;
  display: flex;
  flex-direction: column;
  gap: 1rem;
}

@media (min-width: 768px) {
  .pe-content {
    padding: 1.75rem 1.5rem 3rem;
    gap: 1.25rem;
  }
}

.pe-state {
  min-height: 100dvh;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 1.5rem;
}

.pe-state__card {
  text-align: center;
  max-width: 22rem;
  width: 100%;
}

.pe-state__card--wide {
  max-width: 32rem;
}

.pe-state__text {
  margin-top: 1rem;
  font-weight: 600;
  color: var(--color-text);
}

.pe-error-badge {
  width: 3.25rem;
  height: 3.25rem;
  margin: 0 auto 1rem;
  display: grid;
  place-items: center;
  border-radius: var(--radius-lg, 1rem);
  background: var(--color-accent-soft);
  color: var(--color-accent);
  font-size: 1.35rem;
}

.pe-error-title {
  font-size: clamp(1.35rem, 3vw, 1.85rem);
  font-weight: 700;
  letter-spacing: -0.02em;
  margin-bottom: 0.65rem;
}

.pe-muted {
  color: var(--color-text-muted);
  line-height: 1.55;
  font-size: 0.95rem;
}

.pe-slug {
  margin-top: 1.25rem;
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 0.35rem;
  text-align: left;
}

.pe-slug__label {
  font-size: 0.75rem;
  font-weight: 600;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: var(--color-text-subtle);
}

.pe-slug__value {
  font-size: 0.9rem;
  word-break: break-all;
  color: var(--color-text);
}

.pe-error-logos {
  margin-top: 1.25rem;
  display: flex;
  justify-content: center;
  gap: 0.75rem;
}

.pe-error-logos__img {
  width: 2.25rem;
  height: 2.25rem;
}

.pe-hero {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.85rem;
  text-align: center;
  padding: 1.25rem 1.35rem !important;
}

@media (min-width: 768px) {
  .pe-hero {
    flex-direction: row;
    text-align: left;
    gap: 1.25rem;
    padding: 1.5rem 1.75rem !important;
  }
}

.pe-hero__logo {
  height: 2.75rem;
  width: auto;
  flex-shrink: 0;
}

@media (min-width: 768px) {
  .pe-hero__logo {
    height: 3.5rem;
  }
}

.pe-hero__title {
  flex: 1;
  font-size: clamp(1.35rem, 3.5vw, 2rem);
  font-weight: 700;
  letter-spacing: -0.02em;
  color: var(--color-text);
  line-height: 1.2;
}

.pe-section {
  padding: 1.25rem 1.25rem 1.4rem !important;
}

.pe-springboard-card {
  padding: 0 !important;
  overflow: hidden;
  border-color: color-mix(in srgb, var(--color-accent) 48%, var(--liquid-border-soft)) !important;
  box-shadow:
    0 18px 40px color-mix(in srgb, var(--color-accent) 18%, transparent),
    0 6px 14px rgba(15, 23, 42, 0.06),
    inset 0 1.5px 0 rgba(255, 255, 255, 0.98) !important;
}

.pe-springboard {
  position: relative;
  isolation: isolate;
  display: flex;
  align-items: center;
  gap: 0.9rem;
  width: 100%;
  margin: 0;
  padding: 1.25rem 1.15rem 1.35rem;
  min-height: 5.75rem;
  border: 0;
  background:
    radial-gradient(85% 140% at 100% 12%, color-mix(in srgb, var(--color-accent) 46%, transparent), transparent 56%),
    linear-gradient(118deg, color-mix(in srgb, var(--color-accent) 22%, #fff) 0%, #fff 54%);
  text-align: left;
  cursor: pointer;
  color: inherit;
  overflow: hidden;
  transition:
    transform 0.18s ease,
    filter 0.18s ease;
}

.pe-springboard--plain {
  text-decoration: none;
}

.pe-springboard::after {
  content: '';
  position: absolute;
  inset: 0;
  pointer-events: none;
  background: linear-gradient(
    115deg,
    transparent 35%,
    color-mix(in srgb, #fff 55%, transparent) 48%,
    transparent 62%
  );
  transform: translateX(-120%);
  opacity: 0.7;
}

.pe-springboard:hover:not(:disabled),
.pe-springboard:focus-visible:not(:disabled) {
  transform: translateY(-2px);
}

.pe-springboard:hover:not(:disabled)::after,
.pe-springboard:focus-visible:not(:disabled)::after {
  animation: pe-springboard-shine 0.7s ease;
}

.pe-springboard:focus-visible {
  outline: 3px solid color-mix(in srgb, var(--color-accent) 55%, transparent);
  outline-offset: -3px;
}

.pe-springboard:disabled {
  cursor: not-allowed;
  opacity: 0.55;
  filter: grayscale(0.25);
}

.pe-springboard__icon {
  position: relative;
  z-index: 1;
  flex-shrink: 0;
  width: 3.15rem;
  height: 3.15rem;
  display: grid;
  place-items: center;
  border-radius: 1rem;
  background: linear-gradient(
    180deg,
    color-mix(in srgb, #fff 22%, var(--color-accent)) 0%,
    var(--color-accent) 100%
  );
  color: var(--color-on-accent, #fff);
  font-size: 1.5rem;
  box-shadow:
    inset 0 1px 0 rgba(255, 255, 255, 0.4),
    0 10px 18px color-mix(in srgb, var(--color-accent) 32%, transparent);
}

.pe-springboard__copy {
  position: relative;
  z-index: 1;
  flex: 1 1 auto;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
}

.pe-springboard__kicker {
  font-size: 0.72rem;
  font-weight: 700;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: var(--color-accent);
}

.pe-springboard__title {
  margin: 0;
  font-size: clamp(1.15rem, 2.8vw, 1.55rem);
  font-weight: 800;
  letter-spacing: -0.03em;
  line-height: 1.2;
  color: var(--color-text);
}

.pe-springboard__go {
  position: relative;
  z-index: 1;
  flex-shrink: 0;
  width: 2.7rem;
  height: 2.7rem;
  display: grid;
  place-items: center;
  border-radius: 999px;
  color: var(--color-on-accent, #fff);
  background: linear-gradient(
    180deg,
    color-mix(in srgb, #fff 18%, var(--color-accent)) 0%,
    var(--color-accent) 55%,
    var(--color-accent-hover) 100%
  );
  box-shadow:
    0 8px 18px color-mix(in srgb, var(--color-accent) 38%, transparent),
    inset 0 1px 0 rgba(255, 255, 255, 0.35);
  font-size: 1.2rem;
  transition: transform 0.18s ease;
}

.pe-springboard:hover:not(:disabled) .pe-springboard__go,
.pe-springboard:focus-visible:not(:disabled) .pe-springboard__go {
  transform: translateX(4px);
}

.pe-springboard__lanes {
  position: absolute;
  right: 4.6rem;
  top: 50%;
  z-index: 0;
  display: none;
  flex-direction: column;
  gap: 0.38rem;
  width: min(42%, 16rem);
  opacity: 0.8;
  pointer-events: none;
  transform: translateY(-50%);
  transition: transform 0.18s ease, opacity 0.18s ease;
}

.pe-springboard:hover:not(:disabled) .pe-springboard__lanes,
.pe-springboard:focus-visible:not(:disabled) .pe-springboard__lanes {
  transform: translate(-0.45rem, -50%);
  opacity: 1;
}

.pe-springboard__lane {
  display: flex;
  gap: 0.32rem;
}

.pe-springboard__block {
  height: 0.62rem;
  border-radius: 999px;
  background: var(--pe-lane, var(--color-accent));
  box-shadow: 0 2px 6px color-mix(in srgb, var(--pe-lane, var(--color-accent)) 35%, transparent);
}

.pe-springboard__lane:nth-child(1) .pe-springboard__block:nth-child(1) { flex: 1.4; }
.pe-springboard__lane:nth-child(1) .pe-springboard__block:nth-child(2) { flex: 0.8; }
.pe-springboard__lane:nth-child(1) .pe-springboard__block:nth-child(3) { flex: 1.1; }
.pe-springboard__lane:nth-child(2) .pe-springboard__block:nth-child(1) { flex: 0.7; }
.pe-springboard__lane:nth-child(2) .pe-springboard__block:nth-child(2) { flex: 1.6; }
.pe-springboard__lane:nth-child(2) .pe-springboard__block:nth-child(3) { flex: 0.9; }
.pe-springboard__lane:nth-child(3) .pe-springboard__block:nth-child(1) { flex: 1.2; }
.pe-springboard__lane:nth-child(3) .pe-springboard__block:nth-child(2) { flex: 1.1; }
.pe-springboard__lane:nth-child(3) .pe-springboard__block:nth-child(3) { flex: 0.7; }

@keyframes pe-springboard-shine {
  to { transform: translateX(120%); }
}

@media (prefers-reduced-motion: reduce) {
  .pe-springboard,
  .pe-springboard__go,
  .pe-springboard__lanes {
    transition: none;
  }

  .pe-springboard:hover:not(:disabled)::after,
  .pe-springboard:focus-visible:not(:disabled)::after {
    animation: none;
  }

  .pe-springboard:hover:not(:disabled) .pe-springboard__lanes,
  .pe-springboard:focus-visible:not(:disabled) .pe-springboard__lanes {
    transform: translateY(-50%);
  }
}

@media (min-width: 768px) {
  .pe-section {
    padding: 1.5rem 1.6rem 1.65rem !important;
  }

  .pe-springboard {
    gap: 1.1rem;
    padding: 1.45rem 1.45rem 1.55rem;
    min-height: 7rem;
  }

  .pe-springboard__icon {
    width: 3.35rem;
    height: 3.35rem;
    font-size: 1.6rem;
  }

  .pe-springboard__copy {
    padding-right: min(42%, 14.5rem);
  }

  .pe-springboard--plain .pe-springboard__copy {
    padding-right: 0;
  }

  .pe-springboard__go {
    width: 3rem;
    height: 3rem;
    font-size: 1.3rem;
  }

  .pe-springboard__lanes {
    display: flex;
  }
}

.pe-info-grid {
  display: grid;
  grid-template-columns: 1fr;
  gap: 1rem;
}

@media (min-width: 768px) {
  .pe-info-grid {
    grid-template-columns: 1fr 1fr;
    gap: 1.25rem;
  }
}

.pe-info-block {
  border-radius: var(--radius-lg, 1rem);
  border: 1px solid color-mix(in srgb, var(--color-border-strong) 60%, transparent);
  background: color-mix(in srgb, var(--color-bg-muted) 55%, transparent);
  padding: 1rem 1.1rem;
}

.pe-info-block__title {
  display: flex;
  align-items: center;
  gap: 0.45rem;
  font-size: 0.95rem;
  font-weight: 700;
  margin-bottom: 0.65rem;
  color: var(--color-text);
}

.pe-info-block__title i {
  color: var(--color-accent);
}

.pe-info-block__text {
  font-size: 1.05rem;
  font-weight: 600;
  color: var(--color-text);
  line-height: 1.4;
}

.pe-map {
  margin-top: 0.85rem;
}

.pe-info-stack {
  display: flex;
  flex-direction: column;
  gap: 1rem;
}

.pe-quali {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  margin: 0;
  padding: 0;
  list-style: none;
}

.pe-quali__row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.35rem 0.6rem;
}

.pe-quali__program {
  display: inline-flex;
  align-items: center;
  padding: 0.12rem 0.55rem;
  border-radius: 999px;
  font-size: 0.78rem;
  font-weight: 700;
  color: #fff;
  background: var(--quali-color, var(--color-accent));
}

.pe-quali__text {
  font-weight: 600;
  color: var(--color-text);
  line-height: 1.4;
}

.pe-contacts {
  display: flex;
  flex-direction: column;
  gap: 0.65rem;
}

.pe-contact {
  display: flex !important;
  flex-direction: column;
  align-items: flex-start !important;
  gap: 0.15rem;
  text-align: left;
}

.pe-contact__name {
  font-weight: 650;
  color: var(--color-text);
}

.pe-contact__email {
  color: var(--color-accent);
  font-weight: 550;
  text-decoration: none;
}

.pe-contact__email:hover {
  text-decoration: underline;
}

.pe-contact__meta {
  font-size: 0.8rem;
  color: var(--color-text-muted);
}

.pe-helper-programs {
  margin-top: 1rem;
}

.pe-helper-scope-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 2rem;
  height: 2rem;
  font-size: 1.15rem;
  line-height: 1;
  color: var(--pe-program);
}

.pe-helper-scope-empty {
  display: flex;
  align-items: center;
  gap: 0.4rem;
  margin: 0;
  font-size: 0.9rem;
}

.pe-helper-scope-empty__icon {
  color: var(--color-success, #16a34a);
}

/* Higher specificity than .pe-lane-item__body (defined later): one row, label left, arrow right. */
.pe-lane-item__body.pe-helper-role {
  grid-column: 1 / -1;
  flex-direction: row;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  min-height: 2.1rem;
  margin: -0.2rem -0.45rem;
  padding: 0.2rem 0.45rem;
  color: inherit;
  text-decoration: none;
  border-radius: 0.5rem;
  transition: background-color 0.15s ease;
}

.pe-lane-item__body.pe-helper-role:hover,
.pe-lane-item__body.pe-helper-role:focus-visible {
  background: color-mix(in srgb, var(--pe-program, var(--color-accent)) 9%, transparent);
}

.pe-helper-role__arrow {
  flex: none;
  font-size: 1.25rem;
  color: var(--pe-program, var(--color-accent));
  opacity: 0.55;
  transition: opacity 0.15s ease, transform 0.15s ease;
}

.pe-helper-role:hover .pe-lane-item__label,
.pe-helper-role:focus-visible .pe-lane-item__label {
  color: var(--pe-program, var(--color-accent));
}

.pe-helper-role:hover .pe-helper-role__arrow,
.pe-helper-role:focus-visible .pe-helper-role__arrow {
  opacity: 1;
  transform: translateX(2px);
}

.pe-helper-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem 1rem;
  margin-top: 1rem;
}

.pe-helper-cta {
  display: inline-block;
  margin: 0.85rem 0 0;
  font-size: 0.9rem;
  font-weight: 550;
  color: var(--color-accent);
  text-decoration: none;
}

.pe-helper-cta:hover {
  text-decoration: underline;
}

.pe-volunteer-form-intro {
  margin-bottom: 1rem;
}

.pe-entry-link {
  display: inline-flex;
  text-decoration: none;
}

.pe-times-stand {
  margin: -0.35rem 0 1rem;
}

.pe-lane-grid {
  display: grid;
  grid-template-columns: 1fr;
  gap: 1rem;
  align-items: start;
}

@media (min-width: 768px) {
  .pe-lane-grid {
    grid-template-columns: repeat(var(--pe-lane-count, 1), minmax(0, 1fr));
    gap: 1.25rem;
  }
}

.pe-lane {
  --pe-program: var(--color-accent);
  border-left: 3px solid var(--pe-program);
  gap: 0.75rem;
}

.pe-lane__head {
  display: flex;
  align-items: center;
  gap: 0.55rem;
  min-width: 0;
}

.pe-lane__logo {
  flex-shrink: 0;
}

.pe-lane__title {
  margin: 0;
  flex: 1;
  font-size: 0.95rem;
  font-weight: 700;
  letter-spacing: -0.01em;
  line-height: 1.3;
  min-width: 0;
}

.pe-lane__cap {
  flex-shrink: 0;
  font-size: 0.72rem;
  font-weight: 700;
  letter-spacing: 0.02em;
  padding: 0.22rem 0.55rem;
  border-radius: var(--radius-full);
  background: color-mix(in srgb, var(--pe-program) 14%, transparent);
  color: var(--pe-program);
  white-space: nowrap;
}

.pe-lane__bar {
  height: 0.28rem;
  border-radius: 999px;
  background: color-mix(in srgb, var(--pe-program) 12%, transparent);
  overflow: hidden;
}

.pe-lane__bar-fill {
  display: block;
  height: 100%;
  border-radius: inherit;
  background: var(--pe-program);
}

.pe-lane-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
}

.pe-lane-day {
  margin: 0.6rem 0 0.15rem;
  padding: 0.2rem 0.1rem;
  font-weight: 700;
  font-size: 0.95rem;
  color: var(--pe-program);
  border-bottom: 2px solid color-mix(in srgb, var(--pe-program) 40%, transparent);
}

.pe-lane-list > .pe-lane-day:first-child {
  margin-top: 0;
}

.pe-lane-group {
  display: flex;
  align-items: center;
  gap: 0.45rem;
  margin: 0.6rem 0 0.15rem;
  font-size: 0.7rem;
  font-weight: 800;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  color: var(--color-text-muted);
}

.pe-lane-group:first-child {
  margin-top: 0;
}

.pe-lane-group__dot {
  width: 0.5rem;
  height: 0.5rem;
  border-radius: 999px;
  flex-shrink: 0;
}

.pe-lane-item--group {
  border-left: 4px solid var(--pe-group-color);
  padding-left: 0.6rem;
}

.pe-lane-item {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  gap: 0.75rem;
  align-items: start;
  padding: 0.55rem 0.15rem;
  border-top: 1px solid color-mix(in srgb, var(--color-border-strong) 28%, transparent);
}

.pe-lane-day + .pe-lane-item {
  border-top: none;
}

.pe-lane-item:first-child {
  border-top: none;
  padding-top: 0.15rem;
}

.pe-lane-item__key {
  display: flex;
  align-items: center;
  justify-content: center;
  min-width: 3.7rem;
  min-height: 2.35rem;
  padding: 0.35rem 0.45rem;
  border-radius: var(--radius);
  background: color-mix(in srgb, var(--pe-program) 14%, transparent);
  color: var(--pe-program);
  font-size: 0.92rem;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  letter-spacing: -0.03em;
  text-align: center;
  line-height: 1;
  white-space: nowrap;
}

.pe-lane-item__body {
  display: flex;
  flex-direction: column;
  justify-content: center;
  min-height: 2.35rem;
  min-width: 0;
  gap: 0.12rem;
}

.pe-lane-item__label {
  font-size: 0.9rem;
  font-weight: 600;
  line-height: 1.3;
  color: var(--color-text);
}

.pe-lane-item__meta {
  font-size: 0.78rem;
  color: var(--color-text-muted);
  line-height: 1.35;
}

.pe-logos {
  margin-top: 0.25rem;
}

.pe-logos__grid {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: 0.85rem 1.25rem;
}

.pe-logos__item {
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 0.65rem 0.85rem;
  border-radius: calc(var(--radius-lg, 1rem) - 2px);
  background: color-mix(in srgb, #ffffff 88%, transparent);
  border: 1px solid color-mix(in srgb, var(--color-border-strong) 55%, transparent);
  transition: transform 0.15s ease, box-shadow 0.15s ease;
}

.pe-logos__item:not(.pe-logos__item--static):hover {
  transform: translateY(-1px);
  box-shadow: 0 8px 18px rgba(15, 23, 42, 0.08);
}

.pe-logos__item img {
  height: 2.5rem;
  max-width: 7rem;
  object-fit: contain;
}

@media (min-width: 768px) {
  .pe-logos__item img {
    height: 3rem;
    max-width: 8.5rem;
  }
}
</style>
