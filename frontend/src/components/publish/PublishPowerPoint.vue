<script setup lang="ts">
/**
 * Ausgabe → PowerPoint (FLOW-1627): Ablegen und Löschen von Vorlagen nur mit Inline-Admin,
 * vorbereitete Vorlagen (höchstens 5, in FLOW abgelegt) oder eine hochgeladene Datei
 * gefüllt für die Veranstaltung herunterladen.
 */
import {computed, nextTick, onMounted, ref, watch} from 'vue'
import Spinner from '@/components/atoms/Spinner.vue'
import ConfirmationModal from '@/components/molecules/ConfirmationModal.vue'
import axios from 'axios'
import {useEventStore} from '@/stores/event'
import {useAuth} from '@/composables/useAuth'
import {useAdminInlineVisibility} from '@/composables/useAdminInlineVisibility'
import PageTabs from '@hands-on/glass/page-tabs'
import ScreenHelpButton from '@/components/atoms/ScreenHelpButton.vue'

defineOptions({name: 'PublishPowerPoint'})

type Item = {key: string, label: string, value: string}
type Group = {title: string, items: Item[]}
type ListField = {field: string, label: string, example: string}
type List = {title: string, prefix: string, count: number, columns: boolean, fields: ListField[]}
type ImageSlot = {key: string, label: string, previews: string[]}
type Condition = {key: string, label: string, holds: boolean}
type Template = {name: string, size: number, modified: string}
type FillResult = {filename: string, file: string, replaced: string[], unknown: string[]}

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
const templateInput = ref<HTMLInputElement | null>(null)
/** '' = idle, 'upload', 'store' or the name of the template being filled. */
const busy = ref('')
const fillError = ref('')
const resultBox = ref<HTMLElement | null>(null)
const report = ref<{source: string, replaced: string[], unknown: string[]} | null>(null)
const copied = ref('')
const templates = ref<Template[]>([])
const maxTemplates = ref(5)
const templateError = ref('')
const activeTab = ref('')

const rowLists = computed(() => lists.value.filter(list => !list.columns))
const groupLists = computed(() => lists.value.filter(list => list.columns))
const tabs = computed(() => [
  ...groups.value.map(group => ({id: `group:${group.title}`, label: group.title})),
  ...(images.value.length ? [{id: 'images', label: 'Bilder'}] : []),
  ...(rowLists.value.length ? [{id: 'lists', label: 'Listen'}] : []),
  ...(groupLists.value.length ? [{id: 'groups', label: 'Gruppen'}] : []),
  ...(conditions.value.length ? [{id: 'slides', label: 'Folien'}] : []),
])
watch(tabs, list => {
  if (!list.some(tab => tab.id === activeTab.value)) activeTab.value = list[0]?.id ?? ''
})

async function loadPlaceholders() {
  if (!eventId.value) return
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

async function loadTemplates() {
  try {
    const {data} = await axios.get<{templates: Template[], max: number}>('/powerpoint/templates')
    templates.value = data.templates
    maxTemplates.value = data.max
  } catch (e: any) {
    templateError.value = e?.response?.data?.error || 'Vorlagen konnten nicht geladen werden.'
  }
}

onMounted(() => {
  initializeUserRoles()
  void loadPlaceholders()
  void loadTemplates()
})
watch(eventId, () => {
  report.value = null
  void loadPlaceholders()
})

/** Official program names carry <i>FIRST</i>: shown italic here as in the filled file, without HTML. */
function formatted(value: string): { text: string, italic: boolean }[] {
  const parts: { text: string, italic: boolean }[] = []
  let italic = false
  for (const piece of value.split(/(<\/?(?:i|em)>)/i)) {
    if (/^<(i|em)>$/i.test(piece)) italic = true
    else if (/^<\/(i|em)>$/i.test(piece)) italic = false
    else if (piece !== '') parts.push({ text: piece.replace(/<\/?(?:b|strong)>/gi, ''), italic })
  }
  return parts
}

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

function errorText(e: any, fallback: string): string {
  return e?.response?.data?.error
    || (e?.response?.status === 413 ? 'Die Datei ist zu groß für den Server.' : fallback)
}

async function runFill(source: string, busyKey: string, request: () => Promise<{data: FillResult}>) {
  busy.value = busyKey
  fillError.value = ''
  report.value = null
  try {
    const {data} = await request()
    download(data.file, data.filename)
    report.value = {source, replaced: data.replaced, unknown: data.unknown}
  } catch (e: any) {
    fillError.value = errorText(e, 'Die Vorlage konnte nicht gefüllt werden.')
  } finally {
    busy.value = ''
    await nextTick()
    resultBox.value?.scrollIntoView({behavior: 'smooth', block: 'nearest'})
  }
}

async function onFile(event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file || !eventId.value) return

  const form = new FormData()
  form.append('template', file)
  await runFill(file.name, 'upload', () => axios.post(`/events/${eventId.value}/powerpoint/fill`, form))
}

function fillTemplate(name: string) {
  if (!eventId.value) return
  void runFill(displayName(name), name, () => axios.post(
    `/events/${eventId.value}/powerpoint/templates/${encodeURIComponent(name)}/fill`,
  ))
}

async function downloadTemplate(name: string) {
  busy.value = `download:${name}`
  templateError.value = ''
  try {
    const {data} = await axios.get(`/powerpoint/templates/${encodeURIComponent(name)}`, {responseType: 'blob'})
    saveBlob(data, name)
  } catch {
    templateError.value = 'Die Vorlage konnte nicht heruntergeladen werden.'
  } finally {
    busy.value = ''
  }
}

const templateToDelete = ref('')

async function deleteTemplate() {
  const name = templateToDelete.value
  templateToDelete.value = ''
  templateError.value = ''
  try {
    const {data} = await axios.delete(`/powerpoint/templates/${encodeURIComponent(name)}`)
    templates.value = data.templates
  } catch (e: any) {
    templateError.value = errorText(e, 'Die Vorlage konnte nicht gelöscht werden.')
  }
}

function pickTemplate() {
  templateInput.value?.click()
}

async function onTemplateFile(event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file) return

  busy.value = 'store'
  templateError.value = ''
  try {
    const form = new FormData()
    form.append('template', file)
    const {data} = await axios.post('/powerpoint/templates', form)
    templates.value = data.templates
  } catch (e: any) {
    templateError.value = errorText(e, 'Die Vorlage konnte nicht abgelegt werden.')
  } finally {
    busy.value = ''
  }
}

function displayName(name: string): string {
  return name.replace(/\.pptx$/i, '')
}

function formatSize(bytes: number): string {
  return bytes >= 1024 * 1024
    ? `${(bytes / 1024 / 1024).toFixed(1).replace('.', ',')} MB`
    : `${Math.max(1, Math.round(bytes / 1024))} KB`
}

function formatDate(iso: string): string {
  return new Date(iso).toLocaleString('de-DE', {dateStyle: 'short', timeStyle: 'short'})
}

function download(base64: string, filename: string) {
  const bytes = Uint8Array.from(atob(base64), c => c.charCodeAt(0))
  saveBlob(new Blob([bytes], {type: 'application/vnd.openxmlformats-officedocument.presentationml.presentation'}), filename)
}

function saveBlob(blob: Blob, filename: string) {
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = filename
  a.click()
  URL.revokeObjectURL(url)
}
</script>

<template>
  <div class="vol-page pptx-page">
    <header class="vol-page__header">
      <div>
        <div class="vol-page__title-row">
          <h1 class="vol-page__title">PowerPoint</h1>
          <ScreenHelpButton/>
        </div>
        <p class="vol-page__sub">Vorlagen mit den Daten der gewählten Veranstaltung füllen lassen.</p>
      </div>
    </header>

    <section class="glass-card liquid-surface-inner pptx-page__box">
      <h2 class="pptx-page__group">Vorbereitete Vorlagen</h2>
      <p class="glass-settings-hint !mt-0">
        Gilt für alle Veranstaltungen. „Füllen“ liefert die Vorlage mit den Daten dieser Veranstaltung,
        „Herunterladen“ die leere Vorlage zum Bearbeiten.
        <template v-if="showAdminInline">Eine Vorlage mit demselben Namen ersetzt die vorhandene.</template>
      </p>
      <div class="pptx-page__cards">
        <div v-for="template in templates" :key="template.name" class="glass-stack-card pptx-page__card">
          <div class="pptx-page__card-head">
            <i class="bi bi-file-earmark-slides pptx-page__card-icon" aria-hidden="true"/>
            <div class="min-w-0">
              <div class="pptx-page__card-name" :title="template.name">{{ displayName(template.name) }}</div>
              <div class="pptx-page__card-meta">{{ formatSize(template.size) }} · {{ formatDate(template.modified) }}</div>
            </div>
          </div>
          <div class="pptx-page__card-actions">
            <button
              type="button"
              class="glass-btn-accent glass-btn--sm"
              :disabled="!!busy || !eventId"
              @click="fillTemplate(template.name)"
            >
              <Spinner v-if="busy === template.name" size="sm" inherit/>
              {{ busy === template.name ? 'Fülle…' : 'Füllen' }}
            </button>
            <button
              type="button"
              class="glass-btn-secondary glass-btn--sm"
              :disabled="!!busy"
              @click="downloadTemplate(template.name)"
            >
              <Spinner v-if="busy === `download:${template.name}`" size="sm"/>
              {{ busy === `download:${template.name}` ? 'Lade…' : 'Herunterladen' }}
            </button>
            <button
              v-if="showAdminInline"
              type="button"
              class="glass-btn-icon glass-btn-icon--danger pptx-page__delete"
              title="Vorlage löschen"
              aria-label="Vorlage löschen"
              :disabled="!!busy"
              @click="templateToDelete = template.name"
            ><i class="bi bi-trash" aria-hidden="true"/></button>
          </div>
        </div>
        <button
          v-if="showAdminInline"
          type="button"
          class="glass-stack-card glass-stack-card--dashed glass-stack-card--interactive pptx-page__card pptx-page__add"
          :disabled="!!busy"
          @click="pickTemplate"
        >
          <i class="bi bi-shield-lock pptx-page__admin-mark" title="Admin" aria-hidden="true"/>
          <i class="bi bi-plus-lg" aria-hidden="true"/>
          <span>{{ busy === 'store' ? 'Wird abgelegt …' : 'Vorlage ablegen' }}</span>
          <span class="pptx-page__card-meta">
            {{ templates.length >= maxTemplates
              ? `Schon ${maxTemplates} Vorlagen: nur Ersetzen gleichnamiger möglich`
              : `${templates.length} von ${maxTemplates}` }}
          </span>
        </button>
        <p v-if="!templates.length && !showAdminInline" class="pptx-page__empty">Noch keine Vorlagen abgelegt.</p>
        <input ref="templateInput" type="file" accept=".pptx" class="hidden" @change="onTemplateFile">
      </div>
      <p v-if="templateError" class="pptx-page__error">{{ templateError }}</p>
    </section>

    <section class="glass-card liquid-surface-inner pptx-page__box">
      <h2 class="pptx-page__group">Eigene Datei füllen</h2>
      <p class="glass-settings-hint !mt-0">
        Eine .pptx hochladen und gefüllt zurückbekommen. FLOW speichert diese Datei nicht.
      </p>
      <div class="pptx-page__actions">
        <button type="button" class="glass-btn-accent" :disabled="!!busy || !eventId" @click="pick">
          <Spinner v-if="busy === 'upload'" size="sm" inherit/>
          {{ busy === 'upload' ? 'Wird gefüllt …' : 'Datei hochladen und füllen' }}
        </button>
        <input ref="fileInput" type="file" accept=".pptx" class="hidden" @change="onFile">
      </div>
    </section>

    <div ref="resultBox">
    <div v-if="fillError" class="glass-alert-error pptx-page__result" role="alert">
      <i class="bi bi-x-circle-fill pptx-page__result-icon pptx-page__result-icon--error" aria-hidden="true"/>
      <div>
        <p class="pptx-page__result-title">Das Füllen hat nicht geklappt.</p>
        <p>{{ fillError }}</p>
      </div>
    </div>
    <div
      v-else-if="report && report.unknown.length"
      class="glass-alert-warning pptx-page__result"
      role="status"
    >
      <i class="bi bi-exclamation-triangle-fill pptx-page__result-icon pptx-page__result-icon--warning" aria-hidden="true"/>
      <div>
        <p class="pptx-page__result-title">
          {{ report.source }} ist fertig, aber {{ report.unknown.length === 1 ? 'ein Platzhalter wurde' : `${report.unknown.length} Platzhalter wurden` }} nicht erkannt.
        </p>
        <p>
          {{ report.replaced.length }} Platzhalter sind gefüllt, der Download läuft. Diese stehen unverändert in der Datei,
          bitte Schreibweise mit der Liste unten vergleichen:
        </p>
        <div class="pptx-page__unknown-list">
          <code v-for="key in report.unknown" :key="key" class="pptx-page__unknown">{{ placeholder(key) }}</code>
        </div>
      </div>
    </div>
    <div v-else-if="report" class="pptx-page__result pptx-page__result--success" role="status">
      <i class="bi bi-check-circle-fill pptx-page__result-icon pptx-page__result-icon--success" aria-hidden="true"/>
      <div>
        <p class="pptx-page__result-title">{{ report.source }} ist fertig, alle Platzhalter wurden erkannt.</p>
        <p>{{ report.replaced.length }} Platzhalter sind gefüllt, der Download läuft.</p>
      </div>
    </div>
    </div>

    <section class="glass-card liquid-surface-inner pptx-page__box">
      <h2 class="pptx-page__group">Platzhalter</h2>
      <p class="glass-settings-hint !mt-0">
        Platzhalter wie <code>{{ placeholder('Veranstaltung') }}</code> in ein beliebiges Textfeld der Vorlage tippen.
        Groß- und Kleinschreibung ist egal, die Formatierung bleibt erhalten. Ein Klick kopiert den Platzhalter.
      </p>
      <p v-if="loadError" class="pptx-page__error">{{ loadError }}</p>
      <PageTabs
        v-if="tabs.length"
        compact
        class="!mx-0 pptx-page__tabs"
        aria-label="Art der Platzhalter"
        :tabs="tabs"
        :model-value="activeTab"
        @update:model-value="id => activeTab = String(id)"
      />

      <template v-for="group in groups" :key="group.title">
        <table v-if="activeTab === `group:${group.title}`" class="pptx-page__table">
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
              <td :class="{'pptx-page__empty': !item.value}">
                <template v-if="item.value">
                  <component :is="part.italic ? 'em' : 'span'" v-for="(part, index) in formatted(item.value)" :key="index">{{ part.text }}</component>
                </template>
                <template v-else>leer</template>
              </td>
            </tr>
          </tbody>
        </table>
      </template>

      <div v-if="activeTab === 'images'">
        <p class="pptx-page__help">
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
      </div>

      <div v-if="activeTab === 'lists'">
        <p class="pptx-page__help">
          In einer Tabelle wird die Zeile mit einem Listen-Platzhalter je Eintrag wiederholt, z. B. eine Zeile mit
          <code>{{ placeholder('Team.Name') }}</code> und <code>{{ placeholder('Team.Nummer') }}</code>.
          In normalem Text wird der Absatz wiederholt, so entsteht eine Aufzählung.
        </p>
        <p class="pptx-page__help">
          In einer SmartArt wird der Eintrag mit <code>{{ placeholder('Challenge.Team.Name') }}</code> samt Unterpunkten
          je Team wiederholt. PowerPoint ordnet die SmartArt beim Öffnen neu an, so passen sich die Kästen der Anzahl an.
          Keynote, Google Slides und die Vorschau im Browser zeigen sie erst, nachdem die Datei einmal in PowerPoint
          gespeichert wurde.
        </p>
        <div v-for="list in rowLists" :key="list.prefix" class="pptx-page__list">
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
      </div>

      <div v-if="activeTab === 'groups'">
        <p class="pptx-page__help">
          Eine Tabelle mit einer Musterspalte bauen: oben <code>{{ placeholder('Challenge.Jury.Gruppe') }}</code>,
          darunter ein Aufzählungspunkt mit <code>{{ placeholder('Challenge.Jury.Name') }}</code>. FLOW macht daraus eine
          Spalte je Gruppe mit den Namen als Aufzählung. Die Tabelle behält ihre Breite, die Spalten teilen sie sich.
          In normalem Text stehen die Namen durch Komma getrennt.
        </p>
        <table class="pptx-page__example" aria-label="Beispiel">
          <tbody>
            <tr><td><code>{{ placeholder('Challenge.Jury.Gruppe') }}</code></td><td class="pptx-page__example-arrow" rowspan="2">→</td><td>Jury-Gruppe 1</td><td>Jury-Gruppe 2</td></tr>
            <tr><td>• <code>{{ placeholder('Challenge.Jury.Name') }}</code></td><td>• Anna Meier<br>• Ben Kurz</td><td>• Carla Roth<br>• Dana Lux</td></tr>
          </tbody>
        </table>
        <div v-for="list in groupLists" :key="list.prefix" class="pptx-page__list">
          <h3 class="pptx-page__list-title">{{ list.title }} <span class="pptx-page__count">({{ list.count }} Gruppen)</span></h3>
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
      </div>

      <div v-if="activeTab === 'slides'">
        <p class="pptx-page__help">
          <code>{{ placeholder('#Challenge.Team') }}</code> irgendwo auf eine Folie schreiben: Die Folie gibt es dann einmal je
          Eintrag der Liste, und <code>{{ placeholder('Challenge.Team.Name') }}</code> zeigt darauf den jeweiligen Eintrag.
          Das geht mit jeder Liste. Ist sie leer, entfällt die Folie.
        </p>
        <p class="pptx-page__help">
          <code>{{ placeholder('?Explore') }}</code> auf einer Folie behält sie nur, wenn die Bedingung zutrifft,
          <code>{{ placeholder('?!Explore') }}</code> nur, wenn sie nicht zutrifft. Neben den Bedingungen unten geht jeder
          Platzhalter, jede Liste und jedes Bild: zutreffend, wenn nicht leer, z. B. <code>{{ placeholder('?Logos') }}</code>.
          Die Markierungen selbst verschwinden aus der Folie.
        </p>
        <p class="pptx-page__help">
          Zahlen lassen sich vergleichen: <code>{{ placeholder('?Challenge.Teams.Anzahl<10') }}</code> behält die Folie
          bei weniger als 10 Teams, ebenso mit <code>&gt;</code> und <code>=</code>. Stehen mehrere Bedingungen auf einer
          Folie, müssen alle zutreffen.
        </p>
        <p class="pptx-page__help">
          Ausgeblendete Folien der Vorlage kommen nicht in die gefüllte Datei, z. B. für Notizen oder Platzhalter-Listen.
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
      </div>
    </section>

    <ConfirmationModal
        :show="!!templateToDelete"
        type="danger"
        title="Vorlage löschen?"
        :message="`„${displayName(templateToDelete)}“ wird gelöscht. Das lässt sich nicht rückgängig machen.`"
        confirm-text="Löschen"
        cancel-text="Abbrechen"
        @confirm="deleteTemplate"
        @cancel="templateToDelete = ''"
    />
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
.pptx-page__cards {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(15rem, 1fr));
  gap: 0.7rem;
  margin-top: 0.75rem;
}
.pptx-page__card {
  justify-content: space-between;
  min-height: 7rem;
}
.pptx-page__card-head {
  display: flex;
  gap: 0.6rem;
  align-items: flex-start;
}
.pptx-page__card-icon {
  font-size: 1.5rem;
  color: var(--color-accent, #c0504d);
  line-height: 1;
}
.pptx-page__card-name {
  font-weight: 600;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.pptx-page__card-meta {
  font-size: 0.75rem;
  color: var(--color-text-muted);
}
.pptx-page__card-actions {
  display: flex;
  gap: 0.4rem;
  align-items: center;
}
.pptx-page__delete {
  margin-left: auto;
}
.pptx-page__add {
  align-items: center;
  justify-content: center;
  text-align: center !important;
  gap: 0.25rem;
}
.pptx-page__add {
  position: relative;
}
.pptx-page__add .bi-plus-lg {
  font-size: 1.25rem;
}
.pptx-page__admin-mark {
  position: absolute;
  top: 0.6rem;
  right: 0.75rem;
  color: var(--color-text-muted);
}
.pptx-page__tabs {
  margin: 0.5rem 0 0.75rem;
}
.pptx-page__example {
  font-size: 0.8rem;
  margin: 0 0 0.75rem;
  border-collapse: collapse;
}
.pptx-page__example td {
  border: 1px solid var(--color-border);
  padding: 0.3rem 0.5rem;
  vertical-align: top;
}
.pptx-page__example td.pptx-page__example-arrow {
  border: none;
  vertical-align: middle;
  color: var(--color-text-muted);
}
.pptx-page__help {
  font-size: 0.875rem;
  color: var(--color-text-muted);
  margin-bottom: 0.5rem;
}
.pptx-page__error {
  margin-top: 0.75rem;
  color: var(--color-danger);
}
.pptx-page__result {
  max-width: 56rem;
  margin-bottom: 1rem;
  display: flex;
  gap: 0.75rem;
  align-items: flex-start;
  padding: 0.85rem 1rem;
  border-radius: var(--radius-lg);
  font-size: 0.875rem;
}
.pptx-page__result--success {
  border: 1px solid color-mix(in srgb, #16a34a 35%, var(--color-border));
  background: color-mix(in srgb, #16a34a 12%, var(--color-bg-muted));
  color: var(--color-text);
}
.pptx-page__result-title {
  font-weight: 600;
  margin-bottom: 0.15rem;
}
.pptx-page__result-icon {
  font-size: 1.35rem;
  line-height: 1;
  flex-shrink: 0;
}
.pptx-page__result-icon--success {
  color: var(--color-success, #16a34a);
}
.pptx-page__result-icon--warning {
  color: #b45309;
}
.pptx-page__result-icon--error {
  color: #dc2626;
}
.pptx-page__unknown-list {
  display: flex;
  flex-wrap: wrap;
  gap: 0.35rem;
  margin-top: 0.4rem;
}
.pptx-page__unknown {
  padding: 0.1rem 0.4rem;
  border-radius: var(--radius);
  background: color-mix(in srgb, #ffffff 70%, transparent);
  font-weight: 600;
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
.pptx-page__list + .pptx-page__list {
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
