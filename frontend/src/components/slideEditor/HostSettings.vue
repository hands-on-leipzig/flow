<script setup lang="ts">
import {computed, onMounted, ref} from 'vue';
import axios from 'axios';
import ScreenLink from '@/components/atoms/ScreenLink.vue';
import MediaUpload from '@/components/slideEditor/MediaUpload.vue';
import {useEventMedia} from '@/composables/useEventMedia';
import {DEFAULT_HOST_TEXT, type HostSlideContent} from '@/models/hostSlideContent';
import {websiteAddress} from '@/utils/website';

/** Settings of the slide about the host: name, text, logo, photo and website. */
const props = defineProps<{
  content: HostSlideContent
  eventId: number
}>();

const emit = defineEmits<{
  update: [name: 'name' | 'text' | 'logoId' | 'photoId' | 'website', value: unknown]
}>();

const {media, loaded, uploading, load, upload} = useEventMedia(() => props.eventId);
const logos = ref<{id: number, url: string, title?: string | null}[]>([]);

onMounted(load);
onMounted(async () => {
  try {
    logos.value = (await axios.get('/logos')).data ?? [];
  } catch (e) {
    console.error('Logos konnten nicht geladen werden:', e);
  }
});

const nothingToShow = computed(() => !props.content.name.trim() && !props.content.logoId);
/** Also while typing; the field itself only changes when it is left. */
const websiteInvalid = computed(() => !!props.content.website.trim() && !websiteAddress(props.content.website));

function text(event: Event): string {
  return (event.target as HTMLInputElement | HTMLTextAreaElement).value;
}

/** Shows the address the way it is opened, with https:// in front. */
function completeWebsite() {
  const address = websiteAddress(props.content.website);
  if (address && address !== props.content.website) emit('update', 'website', address);
}

async function onFiles(files: File[]) {
  const [added] = await upload(files.slice(0, 1));
  if (added) emit('update', 'photoId', added.id);
}
</script>

<template>
  <section class="se-section">
    <h3 class="se-section__title">Gastgeber</h3>
    <label class="flex flex-col gap-1">
      <span class="se-label">Name</span>
      <input class="se-input" type="text" maxlength="100" placeholder="Zum Beispiel Hochschule Musterstadt" :value="content.name"
             @input="emit('update', 'name', text($event))"/>
    </label>
    <p v-if="nothingToShow" class="se-hint se-hint--warn">
      <i class="bi bi-exclamation-triangle"></i> Ohne Name und Logo wird die Folie übersprungen.
    </p>
    <label class="flex flex-col gap-1">
      <span class="se-label">Text</span>
      <textarea class="se-input host-text" rows="4" maxlength="220" :placeholder="DEFAULT_HOST_TEXT" :value="content.text"
                @input="emit('update', 'text', text($event))"></textarea>
    </label>
    <label class="flex flex-col gap-1">
      <span class="se-label">Website</span>
      <input class="se-input" type="url" maxlength="500" placeholder="https://…" :value="content.website"
             @input="emit('update', 'website', text($event))" @change="completeWebsite"/>
    </label>
    <p class="se-hint" :class="{ 'se-hint--warn': websiteInvalid }">
      {{ websiteInvalid ? 'Das ist keine gültige Adresse. Der QR-Code fehlt auf der Folie.' : 'Die Folie zeigt sie als QR-Code.' }}
    </p>
  </section>

  <section class="se-section">
    <h3 class="se-section__title">Logo</h3>
    <div v-if="logos.length" class="choice">
      <label class="choice__item choice__item--none">
        <input type="radio" name="host-logo" :checked="!content.logoId" @change="emit('update', 'logoId', null)"/>
        <span>Ohne</span>
      </label>
      <label v-for="logo in logos" :key="logo.id" class="choice__item" :title="logo.title ?? ''">
        <input type="radio" name="host-logo" :checked="content.logoId === logo.id" :aria-label="logo.title || 'Logo'"
               @change="emit('update', 'logoId', logo.id)"/>
        <img :src="logo.url" alt="" loading="lazy" class="choice__logo"/>
      </label>
    </div>
    <p v-else class="se-hint">Noch keine Logos hochgeladen.</p>
    <ScreenLink to="/plan/publish/logos" icon/>
  </section>

  <section class="se-section">
    <h3 class="se-section__title">Foto</h3>
    <div v-if="loaded && media.length" class="choice">
      <label class="choice__item choice__item--none">
        <input type="radio" name="host-photo" :checked="!content.photoId" @change="emit('update', 'photoId', null)"/>
        <span>Ohne</span>
      </label>
      <label v-for="medium in media" :key="medium.id" class="choice__item" :title="medium.title">
        <input type="radio" name="host-photo" :checked="content.photoId === medium.id" :aria-label="medium.title"
               @change="emit('update', 'photoId', medium.id)"/>
        <img :src="medium.url" alt="" loading="lazy" class="choice__photo"/>
      </label>
    </div>
    <MediaUpload class="!mb-0" :uploading="uploading" @files="onFiles"/>
  </section>
</template>

<style scoped>
.host-text {
  height: auto;
  padding-block: 0.4rem;
  resize: vertical;
}

.choice {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 0.5rem;
}

.choice__item {
  position: relative;
  aspect-ratio: 3 / 2;
  overflow: hidden;
  border: 1px solid var(--color-border-strong);
  border-radius: 6px;
  background: #fff;
  cursor: pointer;
}

.choice__item--none {
  display: flex;
  align-items: center;
  justify-content: center;
  background: var(--color-bg-muted);
  font-size: 0.8rem;
}

.choice__item:has(input:checked) {
  outline: 2px solid var(--color-accent);
}

.choice__item:has(input:focus-visible) {
  outline: 2px solid var(--color-accent);
  outline-offset: 2px;
}

.choice__item input {
  position: absolute;
  top: 0.3rem;
  left: 0.3rem;
  z-index: 1;
}

.choice__logo,
.choice__photo {
  width: 100%;
  height: 100%;
}

.choice__logo {
  padding: 0.5rem;
  object-fit: contain;
}

.choice__photo {
  object-fit: cover;
}
</style>
