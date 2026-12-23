<script setup lang="ts">
import {computed, onMounted, ref} from 'vue'
import {RouterLink} from 'vue-router'
import axios from 'axios'
import HelpActionFeedback from '@/components/atoms/HelpActionFeedback.vue'
import {useEventStore} from '@/stores/event'
import {helpJumpPath} from '@/utils/helpRoutes'
import NoticePane from '@/components/molecules/NoticePane.vue'

defineOptions({name: 'HelpCatalog'})

type Topic = {id: number; key: string; name: string; sort_order: number}
type Screen = {id: number; key: string; name: string; route_path: string; description: string | null}
type ActionScreen = {id: number; key: string; name: string; route_path: string}
type Action = {
  id: number
  title: string
  body: string | null
  sort_order: number
  help_topic: number
  open_count: number
  help_screen_ids: number[]
  screens: ActionScreen[]
  topic: {id: number; key: string; name: string} | null
}
type CatalogParameter = {
  id: number
  ui_label: string | null
  ui_description: string | null
  context: string
}

const eventStore = useEventStore()
const topics = ref<Topic[]>([])
const screens = ref<Screen[]>([])
const actions = ref<Action[]>([])
const parameters = ref<CatalogParameter[]>([])
const query = ref('')
const loading = ref(true)

onMounted(async () => {
  try {
    const {data} = await axios.get('/help/catalog')
    topics.value = data.topics ?? []
    screens.value = data.screens ?? []
    actions.value = data.actions ?? []
    parameters.value = data.parameters ?? []
  } finally {
    loading.value = false
  }
})

function byCountThenTitle(a: Action, b: Action) {
  if (a.open_count !== b.open_count) return b.open_count - a.open_count
  const title = a.title.localeCompare(b.title, 'de')
  return title !== 0 ? title : a.id - b.id
}

function hasScreens(action: Action): boolean {
  return (action.help_screen_ids?.length ?? 0) > 0
}

function actionMatches(action: Action, q: string): boolean {
  const needle = q.toLowerCase()
  if ((action.title || '').toLowerCase().includes(needle)) return true
  if ((action.body || '').toLowerCase().includes(needle)) return true
  if (!hasScreens(action)) return false
  if ((action.topic?.name || '').toLowerCase().includes(needle)) return true
  for (const sid of action.help_screen_ids ?? []) {
    const screen = screens.value.find((s) => s.id === sid)
    if ((screen?.name || '').toLowerCase().includes(needle)) return true
    if ((screen?.description || '').toLowerCase().includes(needle)) return true
    const linked = action.screens?.find((s) => s.id === sid)
    if ((linked?.name || '').toLowerCase().includes(needle)) return true
  }
  return false
}

const topTen = computed(() => {
  const q = query.value.trim().toLowerCase()
  const candidates = q
    ? actions.value.filter((action) => actionMatches(action, q))
    : actions.value.filter(hasScreens)
  return candidates.sort(byCountThenTitle).slice(0, 10)
})

const grouped = computed(() => {
  const byTopic = new Map<number, Action[]>()
  for (const action of topTen.value) {
    const list = byTopic.get(action.help_topic) ?? []
    list.push(action)
    byTopic.set(action.help_topic, list)
  }
  return topics.value
    .slice()
    .sort((a, b) => a.sort_order - b.sort_order || a.id - b.id)
    .map((topic) => ({topic, actions: byTopic.get(topic.id) ?? []}))
    .filter((group) => group.actions.length > 0)
})

function parameterMatches(param: CatalogParameter, q: string): boolean {
  const needle = q.toLowerCase()
  if ((param.ui_label || '').toLowerCase().includes(needle)) return true
  return (param.ui_description || '').toLowerCase().includes(needle)
}

const matchingParameters = computed(() => {
  const q = query.value.trim()
  if (!q) return []
  return parameters.value
    .filter((param) => parameterMatches(param, q))
    .slice()
    .sort((a, b) => {
      const label = (a.ui_label || '').localeCompare(b.ui_label || '', 'de')
      return label !== 0 ? label : a.id - b.id
    })
})

const hasActionHits = computed(() => topTen.value.length > 0)
const hasParameterHits = computed(() => matchingParameters.value.length > 0)
const listEmpty = computed(() => !loading.value && !hasActionHits.value && !hasParameterHits.value)
const showTypicalHeading = computed(() => !query.value.trim() || hasActionHits.value || listEmpty.value)

const missingQuery = computed(() => query.value.trim())

const mailto = computed(() => {
  const q = missingQuery.value
  const subject = q ? `Aufgabe nicht in der Hilfe: ${q}` : 'Aufgabe nicht in der Hilfe'
  return 'mailto:flow@hands-on-technology.org?subject=' + encodeURIComponent(subject)
})

function onToggle(event: Event, id: number) {
  const details = event.currentTarget as HTMLDetailsElement
  const opened = ('newState' in event && (event as ToggleEvent).newState === 'open') || details.open
  if (!opened) return
  axios.post(`/help/actions/${id}/open`).catch((e) => console.warn(e))
}

function jumpScreens(action: Action): {screen: ActionScreen; to: string}[] {
  return (action.screens ?? [])
    .map((screen) => ({screen, to: helpJumpPath(screen, eventStore.selectedEvent)}))
    .filter((row): row is {screen: ActionScreen; to: string} => row.to != null)
}

function isStartOrDurationLabel(label: string | null): boolean {
  return /^\s*(start|dauer)\b/i.test(label || '')
}

function parameterRoutePath(param: CatalogParameter): string {
  switch (param.context) {
    case 'expert':
      return '/plan/schedule/expert'
    case 'afternoon':
      return '/plan/schedule/afternoon'
    case 'integration':
      return '/plan/schedule/integration'
    case 'input':
      if (isStartOrDurationLabel(param.ui_label)) return '/plan/schedule/times'
      if (/^\s*explore modus\b/i.test(param.ui_label || '')) return '/plan/schedule/integration'
      return '/plan/schedule'
    default:
      return '/plan/schedule'
  }
}

function parameterJump(param: CatalogParameter): {
  name: string
  to: {path: string; query: {parameter: string}}
} {
  const path = parameterRoutePath(param)
  const screen = screens.value.find((row) => row.route_path === path)
  return {
    name: screen?.name ?? 'Ablauf',
    to: {path, query: {parameter: String(param.id)}},
  }
}

function highlight(text: string): string {
  const q = query.value.trim()
  if (!q) return escapeHtml(text)
  const lower = text.toLowerCase()
  const needle = q.toLowerCase()
  const idx = lower.indexOf(needle)
  if (idx < 0) return escapeHtml(text)
  return (
    escapeHtml(text.slice(0, idx))
    + '<mark>' + escapeHtml(text.slice(idx, idx + q.length)) + '</mark>'
    + escapeHtml(text.slice(idx + q.length))
  )
}

function escapeHtml(value: string): string {
  return value
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
}
</script>

<template>
  <div class="p-4 lg:p-6 max-w-3xl">
    <h1 class="text-2xl font-bold mb-4">Hilfe</h1>

    <NoticePane/>

    <input
        v-model="query"
        type="search"
        class="w-full px-3 py-2 mb-6 border border-[var(--color-border)] rounded-lg bg-white text-[var(--color-text)]"
        placeholder="Suche über alle Bereiche von FLOW…"
    />

    <RouterLink to="/plan/help/generator" class="glass-card liquid-surface-inner help-catalog__feature">
      <i class="bi bi-diagram-3" aria-hidden="true"/>
      <span>
        <strong>So funktioniert der Generator</strong>
        <span class="help-catalog__feature-sub">Wie der Ablauf entsteht und wo die Grenzen sind</span>
      </span>
      <i class="bi bi-arrow-right help-catalog__feature-arrow" aria-hidden="true"/>
    </RouterLink>

    <h2 v-if="showTypicalHeading" class="text-xl font-semibold mb-3">Typische Aufgaben</h2>

    <div v-if="listEmpty" class="help-catalog__missing" role="status">
      <p class="help-catalog__missing-text">
        <template v-if="missingQuery">
          Die Aufgabe „{{ missingQuery }}“ ist in der Hilfe noch nicht beschrieben.
        </template>
        <template v-else>
          Diese Aufgabe ist in der Hilfe noch nicht beschrieben.
        </template>
        Schreib uns an
        <a :href="mailto" class="help-catalog__missing-mail">flow@hands-on-technology.org</a>,
        dann ergänzen wir sie.
      </p>
    </div>

    <div v-else-if="hasActionHits" class="space-y-6">
      <section v-for="group in grouped" :key="group.topic.id">
        <h3 class="text-lg font-semibold mb-2">{{ group.topic.name }}</h3>
        <details
            v-for="action in group.actions"
            :key="action.id"
            class="glass-card liquid-surface-inner p-3 mb-2"
            @toggle="onToggle($event, action.id)"
        >
          <summary class="help-catalog__action-title" v-html="highlight(action.title)"/>
          <p class="help-catalog__action-body">{{ action.body }}</p>
          <div class="help-catalog__action-feedback">
            <HelpActionFeedback :action-id="action.id"/>
          </div>
          <div v-if="jumpScreens(action).length" class="help-catalog__pages">
            <RouterLink
                v-for="row in jumpScreens(action)"
                :key="row.screen.id"
                :to="row.to"
                class="help-catalog__page"
            >
              {{ row.screen.name }}
              <i class="bi bi-arrow-right" aria-hidden="true"/>
            </RouterLink>
          </div>
        </details>
      </section>
    </div>

    <section v-if="hasParameterHits" class="help-catalog__parameters" :class="{'mt-6': hasActionHits}">
      <h2 class="text-xl font-semibold mb-3">Parameter</h2>
      <details
          v-for="param in matchingParameters"
          :key="param.id"
          class="glass-card liquid-surface-inner p-3 mb-2"
      >
        <summary class="help-catalog__action-title" v-html="highlight(param.ui_label || 'Parameter')"/>
        <p v-if="param.ui_description" class="help-catalog__action-body">{{ param.ui_description }}</p>
        <div class="help-catalog__pages">
          <RouterLink :to="parameterJump(param).to" class="help-catalog__page">
            {{ parameterJump(param).name }}
            <i class="bi bi-arrow-right" aria-hidden="true"/>
          </RouterLink>
        </div>
      </details>
    </section>
  </div>
</template>

<style scoped>
.help-catalog__feature {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  padding: 0.85rem 1rem;
  margin-bottom: 1.5rem;
}
.help-catalog__feature > i {
  color: var(--color-accent);
  font-size: 1.25rem;
}
.help-catalog__feature-sub {
  display: block;
  font-size: 0.875rem;
  color: var(--color-text-muted);
}
.help-catalog__feature-arrow {
  margin-left: auto;
}
.help-catalog__missing {
  padding: 0.85rem 1rem;
  border-radius: var(--radius-lg, 0.75rem);
  border: 1px solid var(--color-accent);
  background: color-mix(in srgb, var(--color-accent) 14%, #fff);
}
.help-catalog__missing-text {
  margin: 0;
  font-size: 0.9375rem;
  line-height: 1.45;
  color: var(--color-text);
}
.help-catalog__missing-mail {
  color: var(--color-accent);
  font-weight: 600;
  text-decoration: underline;
  text-underline-offset: 0.12em;
}
.help-catalog__missing-mail:hover {
  text-decoration-thickness: 2px;
}
.help-catalog__action-title {
  cursor: pointer;
  font-size: 0.875rem;
  font-weight: 600;
  line-height: 1.3;
}
.help-catalog__action-body {
  margin: 0.25rem 0 0;
  font-size: 0.875rem;
  font-weight: 400;
  line-height: 1.45;
  white-space: pre-wrap;
}
.help-catalog__action-feedback {
  margin-top: 0.5rem;
}
.help-catalog__pages {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.4rem 0.65rem;
  margin-top: 0.75rem;
}
.help-catalog__page {
  display: inline-flex;
  align-items: center;
  gap: 0.3rem;
  padding: 0.15rem 0;
  color: var(--color-accent);
  font-size: 0.875rem;
  font-weight: 500;
  line-height: 1.3;
  text-decoration: none;
}
.help-catalog__page:hover {
  text-decoration: underline;
  text-underline-offset: 0.14em;
}
.help-catalog__page i {
  font-size: 0.8em;
}
</style>
