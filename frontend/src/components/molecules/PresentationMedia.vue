<script setup lang="ts">
import {computed, onMounted, ref} from 'vue';
import ConfirmationModal from '@/components/molecules/ConfirmationModal.vue';
import IconDangerButton from '@/components/atoms/IconDangerButton.vue';
import MediaUpload from '@/components/slideEditor/MediaUpload.vue';
import {useEventMedia, type EventMedium} from '@/composables/useEventMedia';

const props = defineProps<{ eventId: number }>();

const {media, loaded, uploading, load, upload, remove} = useEventMedia(() => props.eventId);
const emit = defineEmits<{ change: [] }>();
const toDelete = ref<EventMedium | null>(null);

const deleteMessage = computed(() => {
  const slides = toDelete.value?.slides ?? [];
  const names = slides.map((name) => `„${name}“`).join(', ');
  return slides.length
      ? `Das Foto verschwindet auch von ${slides.length === 1 ? 'dieser Folie' : 'diesen Folien'}: ${names}.`
      : 'Das Foto ist auf keiner Folie. Es lässt sich nicht wiederherstellen.';
});

function usage(medium: EventMedium) {
  if (!medium.slides.length) return 'unbenutzt';
  return medium.slides.length === 1 ? 'auf 1 Folie' : `auf ${medium.slides.length} Folien`;
}

async function onFiles(files: File[]) {
  const added = await upload(files);
  if (!added.length) return;
  emit('change');
  // Slides that show all photos have the new ones now, too.
  await load();
}

async function confirmDelete() {
  const id = toDelete.value?.id;
  toDelete.value = null;
  if (!id) return;
  await remove(id);
  emit('change');
}

onMounted(load);
</script>

<template>
  <div>
    <MediaUpload :uploading="uploading" @files="onFiles"/>

    <p v-if="loaded && !media.length && !uploading" class="glass-settings-hint !mb-0">
      Noch keine Fotos. Du fügst sie im Folien-Editor über „Medien“ ein.
    </p>

    <ul class="media-list">
      <li v-for="medium in media" :key="medium.id" class="media-list__item">
        <img :src="medium.url" :alt="medium.title" loading="lazy"/>
        <div class="media-list__row">
          <div class="min-w-0">
            <p class="media-list__title" :title="medium.title">{{ medium.title }}</p>
            <p class="media-list__usage" :title="medium.slides.join(', ')">{{ usage(medium) }}</p>
          </div>
          <IconDangerButton label="Foto löschen" @click="toDelete = medium"/>
        </div>
      </li>
    </ul>

    <ConfirmationModal
        :show="!!toDelete"
        :title="`Foto „${toDelete?.title}“ löschen`"
        :message="deleteMessage"
        type="danger"
        confirm-text="Löschen"
        cancel-text="Abbrechen"
        @confirm="confirmDelete"
        @cancel="toDelete = null"
    />
  </div>
</template>

<style scoped>
.media-list {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(8.5rem, 1fr));
  gap: 0.9rem;
}

.media-list__item {
  min-width: 0;
}

.media-list__item img {
  width: 100%;
  aspect-ratio: 3 / 2;
  border-radius: 8px;
  background: var(--color-bg-muted);
  object-fit: contain;
}

.media-list__row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.35rem;
  margin-top: 0.3rem;
}

.media-list__title {
  overflow: hidden;
  font-size: 0.8rem;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.media-list__usage {
  color: var(--color-text-muted);
  font-size: 0.72rem;
}
</style>
