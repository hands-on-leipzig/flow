<script setup lang="ts">
import {computed, onMounted} from 'vue';
import MediaUpload from '@/components/slideEditor/MediaUpload.vue';
import {useEventMedia} from '@/composables/useEventMedia';
import type {PhotosSlideContent} from '@/models/photosSlideContent';

/** Settings of a slide for photos: how they are shown and which ones. */
const props = defineProps<{
  content: PhotosSlideContent
  eventId: number
}>();

const emit = defineEmits<{
  update: [name: 'layout' | 'photoIds', value: unknown]
}>();

const {media, loaded, uploading, load, upload} = useEventMedia(() => props.eventId);
onMounted(load);

const LAYOUTS = [
  {id: 'single', label: 'Einzeln'},
  {id: 'collage', label: 'Collage'},
];

const chosen = computed(() => props.content.photoIds);
const chosenCount = computed(() => media.value.filter(({id}) => chosen.value?.includes(id)).length);

function toggle(id: number, on: boolean) {
  const others = (chosen.value ?? []).filter((other) => other !== id);
  emit('update', 'photoIds', on ? [...others, id] : others);
}

/** Photos uploaded here are meant for this slide. */
async function onFiles(files: File[]) {
  const added = await upload(files);
  if (chosen.value && added.length) {
    emit('update', 'photoIds', [...chosen.value, ...added.map(({id}) => id)]);
  }
}
</script>

<template>
  <section class="se-section">
    <h3 class="se-section__title">Fotos</h3>
    <div class="flex flex-col gap-1">
      <span class="se-label">Darstellung</span>
      <div class="se-segmented se-segmented--full" role="group" aria-label="Darstellung">
        <button v-for="layout in LAYOUTS" :key="layout.id" type="button"
                :class="{ 'is-active': content.layout === layout.id }" :aria-pressed="content.layout === layout.id"
                @click="emit('update', 'layout', layout.id)">
          {{ layout.label }}
        </button>
      </div>
    </div>

    <div class="flex flex-col gap-1">
      <span class="se-label">Welche Fotos</span>
      <div class="se-segmented se-segmented--full" role="group" aria-label="Welche Fotos">
        <button type="button" :class="{ 'is-active': !chosen }" :aria-pressed="!chosen"
                @click="emit('update', 'photoIds', null)">
          Alle
        </button>
        <button type="button" :class="{ 'is-active': chosen }" :aria-pressed="!!chosen"
                @click="chosen || emit('update', 'photoIds', media.map(({id}) => id))">
          Auswahl
        </button>
      </div>
    </div>

    <p v-if="loaded && !media.length" class="se-hint se-hint--warn">
      <i class="bi bi-exclamation-triangle"></i> Noch keine Fotos. Bis dahin wird die Folie übersprungen.
    </p>
    <p v-else-if="loaded && chosen && !chosenCount" class="se-hint se-hint--warn">
      <i class="bi bi-exclamation-triangle"></i> Nichts ausgewählt. Die Folie wird übersprungen.
    </p>
    <p v-else class="se-hint">
      {{ chosen ? 'Neue Fotos erscheinen erst, wenn du sie auswählst.' : 'Neue Fotos aus „Medien“ erscheinen von selbst.' }}
      Pro Durchlauf sind es höchstens 8, beim nächsten Mal folgen die übrigen.
    </p>

    <div v-if="chosen && media.length" class="photo-choice">
      <label v-for="medium in media" :key="medium.id" class="photo-choice__item" :title="medium.title">
        <input type="checkbox" :checked="chosen.includes(medium.id)" :aria-label="medium.title"
               @change="toggle(medium.id, ($event.target as HTMLInputElement).checked)"/>
        <img :src="medium.url" alt="" loading="lazy"/>
      </label>
    </div>

    <MediaUpload class="!mb-0" :uploading="uploading" @files="onFiles"/>
  </section>
</template>

<style scoped>
.photo-choice {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 0.5rem;
}

.photo-choice__item {
  position: relative;
  cursor: pointer;
}

.photo-choice__item img {
  width: 100%;
  aspect-ratio: 3 / 2;
  border-radius: 6px;
  object-fit: cover;
  opacity: 0.45;
}

.photo-choice__item input {
  position: absolute;
  top: 0.3rem;
  left: 0.3rem;
  z-index: 1;
}

.photo-choice__item input:checked + img {
  opacity: 1;
  outline: 2px solid var(--color-accent);
}

.photo-choice__item input:focus-visible + img {
  outline: 2px solid var(--color-accent);
  outline-offset: 2px;
}
</style>
