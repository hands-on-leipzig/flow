<script setup lang="ts">
/**
 * Ausgabe → PowerPoint (Probe FLOW-1627, nur Inline-Admin):
 * Vorlage hochladen, gefüllt für die Veranstaltung herunterladen. FLOW speichert nichts.
 */
import {computed, onMounted, ref, watch} from 'vue'
import {useRouter} from 'vue-router'
import axios from 'axios'
import {useEventStore} from '@/stores/event'
import {useAuth} from '@/composables/useAuth'
import {useAdminInlineVisibility} from '@/composables/useAdminInlineVisibility'

defineOptions({name: 'PublishPowerPoint'})

type Item = {key: string, label: string, value: string}
type Group = {title: string, items: Item[]}
type ListField = {field: string, label: string, example: string}
type List = {title: string, prefix: string, count: number, fields: ListField[]}
type ImageSlot = {key: string, label: string, previews: string[]}
type Condition = {key: string, label: string, holds: boolean}

const router = useRouter()
const eventStore = useEventStore()
const {initializeUserRoles} = useAuth()
const {showAdminInline} = useAdminInlineVisibility()
const eventId = computed(() => eventStore.selectedEvent?.id)

const groups = ref<Group[]>([])
const lists = ref<List[]>([])
const images = ref<ImageSlot[]>([])
const conditions = ref<Condition[]>([])
const loadError = ref('')
const fileInput = ref<HTMLInputElement | null>(null)
const busy = ref(false)
const fillError = ref('')
const report = ref<{replaced: string[], unknown: string[]} | null>(null)
const copied = ref('')

function redirectIfHidden() {
  initializeUserRoles()
  if (!showAdminInline.value) {
    void router.replace('/plan/publish')
  }
}

async function loadPlaceholders() {
  if (!eventId.value || !showAdminInline.value) return
  loadError.value = ''
  try {
    const {data} = await axios.get<{groups: Group[], lists: List[], images: ImageSlot[], conditions: Condition[]}>(
      `/events/${eventId.value}/powerpoint/placeholders`,
    )
    groups.value = data.groups
    lists.value = data.lists
    images.value = data.images
    conditions.value = data.conditions
  } catch (e: any) {
    loadError.value = e?.response?.data?.error || 'Platzhalter konnten nicht geladen werden.'
  }
}

onMounted(() => {
  redirectIfHidden()
  void loadPlaceholders()
})
watch(showAdminInline, redirectIfHidden)
watch(eventId, () => {
  report.value = null
  void loadPlaceholders()
})

function placeholder(key: string): string {
  return `{{${key}}}`
}

async function copy(key: string) {
  try {
    await navigator.clipboard.writeText(placeholder(key))
    copied.value = key
    setTimeout(() => { if (copied.value === key) copied.value = '' }, 1500)
  } catch {
    /* clipboard not allowed: the text stays selectable */
  }
}

function pick() {
  fileInput.value?.click()
}

async function onFile(event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file || !eventId.value) return

  busy.value = true
  fillError.value = ''
  report.value = null
  try {
    const form = new FormData()
    form.append('template', file)
    const {data} = await axios.post(`/events/${eventId.value}/powerpoint/fill`, form)
    download(data.file, data.filename)
    report.value = {replaced: data.replaced, unknown: data.unknown}
  } catch (e: any) {
    fillError.value = e?.response?.data?.error
      || (e?.response?.status === 413 ? 'Die Datei ist zu groß für den Server.' : 'Die Vorlage konnte nicht gefüllt werden.')
  } finally {
    busy.value = false
  }
}

function download(base64: string, filename: string) {
  const bytes = Uint8Array.from(atob(base64), c => c.charCodeAt(0))
  const blob = new Blob([bytes], {type: 'application/vnd.openxmlformats-officedocument.presentationml.presentation'})
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = filename
  a.click()
  URL.revokeObjectURL(url)
}
</script>

<template>
  <div v-if="showAdminInline" class="vol-page pptx-page">
    <header class="vol-page__header">
      <div>
        <div class="vol-page__title-row">
          <h1 class="vol-page__title">PowerPoint</h1>
        </div>
        <p class="vol-page__sub">Probe: Vorlage hochladen und gefüllt für diese Veranstaltung herunterladen. FLOW speichert nichts.</p>
      </div>
    </header>

    <section class="glass-card liquid-surface-inner pptx-page__box">
      <p class="text-sm text-[var(--color-text-muted)]">
        Platzhalter wie <code>{{ placeholder('Veranstaltung') }}</code> in ein beliebiges Textfeld der Vorlage tippen.
        Groß- und Kleinschreibung ist egal, die Formatierung bleibt erhalten.
      </p>
      <div class="pptx-page__actions">
        <button type="button" class="glass-btn-accent" :disabled="busy || !eventId" @click="pick">
          {{ busy ? 'Wird gefüllt …' : 'Vorlage hochladen und füllen' }}
        </button>
        <input ref="fileInput" type="file" accept=".pptx" class="hidden" @change="onFile">
      </div>
      <p v-if="fillError" class="pptx-page__error">{{ fillError }}</p>
      <div v-if="report" class="pptx-page__report">
        <p>Gefüllt: {{ report.replaced.length }} verschiedene Platzhalter. Der Download läuft.</p>
        <p v-if="report.unknown.length">
          Diese Platzhalter kennt FLOW nicht, sie stehen unverändert in der Datei:
          <code v-for="key in report.unknown" :key="key" class="pptx-page__unknown">{{ placeholder(key) }}</code>
        </p>
      </div>
    </section>

    <p v-if="loadError" class="pptx-page__error">{{ loadError }}</p>

    <section v-for="group in groups" :key="group.title" class="glass-card liquid-surface-inner pptx-page__box">
      <h2 class="pptx-page__group">{{ group.title }}</h2>
      <table class="pptx-page__table">
        <thead>
          <tr><th>Platzhalter</th><th>Bedeutung</th><th>Wert für diese Veranstaltung</th></tr>
        </thead>
        <tbody>
          <tr v-for="item in group.items" :key="item.key">
            <td>
              <button type="button" class="pptx-page__key" title="Kopieren" @click="copy(item.key)">
                {{ placeholder(item.key) }}
                <i class="bi" :class="copied === item.key ? 'bi-check2' : 'bi-copy'"/>
              </button>
            </td>
            <td>{{ item.label }}</td>
            <td :class="{'pptx-page__empty': !item.value}">{{ item.value || 'leer' }}</td>
          </tr>
        </tbody>
      </table>
    </section>

    <section v-if="images.length" class="glass-card liquid-surface-inner pptx-page__box">
      <h2 class="pptx-page__group">Bilder</h2>
      <p class="text-sm text-[var(--color-text-muted)] mb-2">
        Ein Textfeld aufziehen und nur z. B. <code>{{ placeholder('Logos') }}</code> hineinschreiben. FLOW ersetzt das
        Textfeld durch das Bild und passt es ohne Verzerrung in die Fläche ein. Damit die Fläche größer als eine Zeile wird,
        in PowerPoint „Größe nicht automatisch anpassen“ wählen. Alternativ ein Bild einfügen und den Platzhalter in
        dessen Alternativtext schreiben. Mehrere Bilder teilen sich die Fläche nebeneinander. Gibt es kein Bild,
        verschwindet der Platzhalter.
      </p>
      <table class="pptx-page__table">
        <tbody>
          <tr v-for="image in images" :key="image.key">
            <td>
              <button type="button" class="pptx-page__key" title="Kopieren" @click="copy(image.key)">
                {{ placeholder(image.key) }}
                <i class="bi" :class="copied === image.key ? 'bi-check2' : 'bi-copy'"/>
              </button>
            </td>
            <td>{{ image.label }}</td>
            <td>
              <span v-if="!image.previews.length" class="pptx-page__empty">keins</span>
              <img v-for="src in image.previews" :key="src" :src="src" alt="" class="pptx-page__thumb">
            </td>
          </tr>
        </tbody>
      </table>
    </section>

    <section v-if="lists.length" class="glass-card liquid-surface-inner pptx-page__box">
      <h2 class="pptx-page__group">Listen</h2>
      <p class="text-sm text-[var(--color-text-muted)] mb-2">
        In einer Tabelle wird die Zeile mit einem Listen-Platzhalter je Eintrag wiederholt, z. B. eine Zeile mit
        <code>{{ placeholder('Team.Name') }}</code> und <code>{{ placeholder('Team.Nummer') }}</code>.
        In normalem Text wird der Absatz wiederholt, so entsteht eine Aufzählung.
      </p>
      <div v-for="list in lists" :key="list.prefix" class="pptx-page__list">
        <h3 class="pptx-page__list-title">{{ list.title }} <span class="pptx-page__count">({{ list.count }} Einträge)</span></h3>
        <table class="pptx-page__table">
          <tbody>
            <tr v-for="field in list.fields" :key="field.field">
              <td>
                <button type="button" class="pptx-page__key" title="Kopieren" @click="copy(`${list.prefix}.${field.field}`)">
                  {{ placeholder(`${list.prefix}.${field.field}`) }}
                  <i class="bi" :class="copied === `${list.prefix}.${field.field}` ? 'bi-check2' : 'bi-copy'"/>
                </button>
              </td>
              <td>{{ field.label }}</td>
              <td :class="{'pptx-page__empty': !field.example}">{{ field.example ? `z. B. ${field.example}` : 'leer' }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <section v-if="conditions.length" class="glass-card liquid-surface-inner pptx-page__box">
      <h2 class="pptx-page__group">Folien</h2>
      <p class="text-sm text-[var(--color-text-muted)] mb-2">
        <code>{{ placeholder('#Challenge.Team') }}</code> irgendwo auf eine Folie schreiben: Die Folie gibt es dann einmal je
        Eintrag der Liste, und <code>{{ placeholder('Challenge.Team.Name') }}</code> zeigt darauf den jeweiligen Eintrag.
        Das geht mit jeder Liste. Ist sie leer, entfällt die Folie.
      </p>
      <p class="text-sm text-[var(--color-text-muted)] mb-2">
        <code>{{ placeholder('?Explore') }}</code> auf einer Folie behält sie nur, wenn die Bedingung zutrifft,
        <code>{{ placeholder('?!Explore') }}</code> nur, wenn sie nicht zutrifft. Neben den Bedingungen unten geht jeder
        Platzhalter, jede Liste und jedes Bild: zutreffend, wenn nicht leer, z. B. <code>{{ placeholder('?Logos') }}</code>.
        Die Markierungen selbst verschwinden aus der Folie.
      </p>
      <table class="pptx-page__table">
        <tbody>
          <tr v-for="condition in conditions" :key="condition.key">
            <td>
              <button type="button" class="pptx-page__key" title="Kopieren" @click="copy(`?${condition.key}`)">
                {{ placeholder(`?${condition.key}`) }}
                <i class="bi" :class="copied === `?${condition.key}` ? 'bi-check2' : 'bi-copy'"/>
              </button>
            </td>
            <td>{{ condition.label }}</td>
            <td :class="{'pptx-page__empty': !condition.holds}">{{ condition.holds ? 'trifft zu' : 'trifft nicht zu' }}</td>
          </tr>
        </tbody>
      </table>
    </section>
  </div>
</template>

<style scoped>
.pptx-page__box {
  max-width: 56rem;
  margin-bottom: 1rem;
}
.pptx-page__actions {
  margin-top: 0.75rem;
}
.pptx-page__error {
  margin-top: 0.75rem;
  color: var(--color-danger);
}
.pptx-page__report {
  margin-top: 0.75rem;
  font-size: 0.875rem;
}
.pptx-page__unknown {
  margin-left: 0.35rem;
}
.pptx-page__group {
  font-weight: 600;
  margin-bottom: 0.5rem;
}
.pptx-page__table {
  width: 100%;
  font-size: 0.875rem;
  border-collapse: collapse;
}
.pptx-page__table th {
  text-align: left;
  font-weight: 500;
  color: var(--color-text-muted);
  padding: 0.25rem 0.5rem 0.25rem 0;
}
.pptx-page__table td {
  padding: 0.25rem 0.5rem 0.25rem 0;
  vertical-align: top;
}
.pptx-page__key {
  font-family: ui-monospace, monospace;
  white-space: nowrap;
}
.pptx-page__key .bi {
  margin-left: 0.25rem;
  opacity: 0.6;
}
.pptx-page__list {
  margin-top: 0.75rem;
}
.pptx-page__list-title {
  font-weight: 500;
  margin-bottom: 0.25rem;
}
.pptx-page__count {
  color: var(--color-text-muted);
  font-weight: 400;
}
.pptx-page__thumb {
  display: inline-block;
  height: 2rem;
  max-width: 6rem;
  object-fit: contain;
  margin-right: 0.35rem;
  background: #fff;
  border-radius: 0.25rem;
}
.pptx-page__empty {
  color: var(--color-text-muted);
  font-style: italic;
}
</style>
