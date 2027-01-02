<script setup lang="ts">
/**
 * Videos on the help start page: a tile per video, opening SharePoint in a new tab.
 * FLOW admins add, change, delete and sort them right here (inline admin).
 */
import {computed, onMounted, ref} from 'vue'
import axios from 'axios'
import ConfirmationModal from '@/components/molecules/ConfirmationModal.vue'
import draggable from 'vuedraggable'
import Spinner from '@/components/atoms/Spinner.vue'
import {useAuth} from '@/composables/useAuth'
import {useAdminInlineVisibility} from '@/composables/useAdminInlineVisibility'

type Video = {id: number; title: string; url: string; image_url: string | null}
type Form = {id: number | null; title: string; url: string; file: File | null}

const {initializeUserRoles} = useAuth()
const {showAdminInline} = useAdminInlineVisibility()

const videos = ref<Video[]>([])
const form = ref<Form | null>(null)
const busy = ref(false)
const error = ref('')

const visible = computed(() => videos.value.length > 0 || showAdminInline.value)

async function load() {
  const {data} = await axios.get('/help/videos')
  videos.value = data
}

onMounted(() => {
  initializeUserRoles()
  load().catch((e) => console.warn(e))
})

function edit(video?: Video) {
  error.value = ''
  form.value = video
      ? {id: video.id, title: video.title, url: video.url, file: null}
      : {id: null, title: '', url: '', file: null}
}

function pickFile(event: Event) {
  if (form.value) form.value.file = (event.target as HTMLInputElement).files?.[0] ?? null
}

async function run(task: () => Promise<unknown>) {
  busy.value = true
  error.value = ''
  try {
    await task()
  } catch (e: any) {
    error.value = e?.response?.data?.message || 'Speichern hat nicht geklappt.'
  } finally {
    busy.value = false
  }
}

function save() {
  const current = form.value
  if (!current) return
  return run(async () => {
    const body = {title: current.title.trim(), url: current.url.trim()}
    const {data} = current.id
        ? await axios.put(`/admin/help/videos/${current.id}`, body)
        : await axios.post('/admin/help/videos', body)
    // Keep the id: a failed picture upload must not create the video twice.
    current.id = data.id
    if (current.file) {
      const upload = new FormData()
      upload.append('file', current.file)
      await axios.post(`/admin/help/videos/${data.id}/image`, upload)
    }
    await load()
    form.value = null
  })
}

const videoToRemove = ref<Video | null>(null)

function remove() {
  const video = videoToRemove.value
  videoToRemove.value = null
  if (!video) return
  return run(async () => {
    await axios.delete(`/admin/help/videos/${video.id}`)
    await load()
  })
}

function saveOrder() {
  return run(async () => {
    try {
      await axios.post('/admin/help/videos/reorder', {ids: videos.value.map((v) => v.id)})
    } catch (e) {
      await load()
      throw e
    }
  })
}
</script>

<template>
  <aside v-if="visible" class="help-videos" aria-labelledby="help-videos-heading">
    <h2 id="help-videos-heading" class="text-xl font-semibold mb-3">Videos</h2>

    <draggable v-model="videos" item-key="id" :disabled="!showAdminInline || busy" @end="saveOrder">
      <template #item="{element: video}">
        <div class="glass-card liquid-surface-inner help-videos__tile">
          <a :href="video.url" target="_blank" rel="noopener noreferrer">
            <span class="help-videos__picture">
              <img v-if="video.image_url" :src="video.image_url" alt=""/>
              <i class="bi bi-play-circle-fill help-videos__play" aria-hidden="true"/>
            </span>
            <span class="help-videos__title">{{ video.title }}</span>
          </a>
          <div v-if="showAdminInline" class="help-videos__admin">
            <i class="bi bi-shield-lock" title="Admin, zum Sortieren ziehen" aria-hidden="true"/>
            <button type="button" class="glass-btn-icon" title="Bearbeiten" aria-label="Bearbeiten"
                    :disabled="busy" @click="edit(video)">
              <i class="bi bi-pencil" aria-hidden="true"/>
            </button>
            <button type="button" class="glass-btn-icon glass-btn-icon--danger" title="Entfernen" aria-label="Entfernen"
                    :disabled="busy" @click="videoToRemove = video">
              <i class="bi bi-trash" aria-hidden="true"/>
            </button>
          </div>
        </div>
      </template>
    </draggable>

    <template v-if="showAdminInline">
      <form v-if="form" class="glass-card liquid-surface-inner help-videos__form" @submit.prevent="save">
        <label>
          Titel
          <input v-model="form.title" type="text" maxlength="100" required/>
        </label>
        <label>
          Link zu SharePoint
          <input v-model="form.url" type="url" maxlength="2000" required placeholder="https://…"/>
        </label>
        <label>
          Vorschaubild (nur wenn FLOW keins findet)
          <input type="file" accept="image/*" @change="pickFile"/>
        </label>
        <div class="help-videos__buttons">
          <button type="submit" class="glass-btn-primary glass-btn--sm" :disabled="busy">
            <Spinner v-if="busy" size="sm"/>
            Speichern
          </button>
          <button type="button" class="glass-btn-secondary glass-btn--sm" :disabled="busy" @click="form = null">
            Abbrechen
          </button>
        </div>
      </form>
      <button v-else type="button" class="glass-stack-card glass-stack-card--dashed glass-stack-card--interactive help-videos__add"
              @click="edit()">
        <i class="bi bi-shield-lock" title="Admin" aria-hidden="true"/>
        <i class="bi bi-plus-lg" aria-hidden="true"/>
        Video hinzufügen
      </button>
    </template>

    <p v-if="error" class="help-videos__error" role="alert">{{ error }}</p>

    <ConfirmationModal
        :show="!!videoToRemove"
        type="danger"
        title="Video entfernen?"
        :message="`„${videoToRemove?.title}“ erscheint nicht mehr in der Hilfe. Das Video bleibt in SharePoint.`"
        confirm-text="Entfernen"
        cancel-text="Abbrechen"
        @confirm="remove"
        @cancel="videoToRemove = null"
    />
  </aside>
</template>

<style scoped>
.help-videos__tile {
  padding: 0.5rem;
  margin-bottom: 0.75rem;
}
.help-videos__picture {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: center;
  aspect-ratio: 16 / 9;
  overflow: hidden;
  border-radius: 0.5rem;
  background: color-mix(in srgb, var(--color-accent) 12%, transparent);
}
.help-videos__picture img {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  object-fit: cover;
}
.help-videos__play {
  position: relative;
  font-size: 2.5rem;
  color: var(--color-accent);
  filter: drop-shadow(0 0 3px #fff);
}
.help-videos__title {
  display: block;
  margin-top: 0.4rem;
  font-size: 0.875rem;
  font-weight: 600;
  line-height: 1.3;
}
.help-videos__admin {
  display: flex;
  align-items: center;
  gap: 0.35rem;
  margin-top: 0.4rem;
  cursor: grab;
}
.help-videos__admin > i {
  margin-right: auto;
  color: var(--color-text-muted);
}
.help-videos__form {
  display: grid;
  gap: 0.6rem;
  padding: 0.75rem;
  font-size: 0.875rem;
}
.help-videos__form label {
  display: grid;
  gap: 0.25rem;
  min-width: 0;
}
.help-videos__form input {
  width: 100%;
  min-width: 0;
  padding: 0.35rem 0.5rem;
  border: 1px solid var(--color-border);
  border-radius: 0.5rem;
  background: #fff;
  color: var(--color-text);
}
.help-videos__buttons {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}
.help-videos__add {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 0.5rem;
  width: 100%;
  padding: 1rem;
}
.help-videos__error {
  margin-top: 0.5rem;
  font-size: 0.875rem;
  color: var(--color-danger, #b91c1c);
}
</style>
