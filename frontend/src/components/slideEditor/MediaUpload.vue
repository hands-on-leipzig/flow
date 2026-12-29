<script setup lang="ts">
import {ref} from 'vue';

defineProps<{
  /** Photos still to be uploaded. */
  uploading: number
}>();

const emit = defineEmits<{
  files: [files: File[]]
}>();

const fileInput = ref<HTMLInputElement | null>(null);
const dragOver = ref(false);

function onChosen() {
  add(fileInput.value?.files);
  if (fileInput.value) fileInput.value.value = '';
}

function onDrop(event: DragEvent) {
  dragOver.value = false;
  add(event.dataTransfer?.files);
}

function add(list?: FileList | null) {
  const files = Array.from(list ?? []);
  if (files.length) emit('files', files);
}
</script>

<template>
  <div class="media-upload" :class="{ 'is-over': dragOver }"
       @dragover.prevent="dragOver = true" @dragleave="dragOver = false" @drop.prevent="onDrop">
    <i class="bi bi-cloud-arrow-up text-2xl" aria-hidden="true"></i>
    <div class="text-sm">
      <p aria-live="polite">
        <template v-if="uploading">Wird hochgeladen… noch {{ uploading }}</template>
        <template v-else>
          Fotos hierher ziehen oder
          <button type="button" class="underline font-medium" @click="fileInput?.click()">auswählen</button>
        </template>
      </p>
      <p class="media-upload__hint">
        Slideshows sind öffentlich. Zeige nur Fotos, für die du die Erlaubnis der abgebildeten Personen hast.
      </p>
    </div>
    <input ref="fileInput" type="file" accept="image/*" multiple class="hidden" @change="onChosen"/>
  </div>
</template>

<style scoped>
.media-upload {
  display: flex;
  align-items: center;
  gap: 0.9rem;
  margin-bottom: 1rem;
  padding: 0.9rem 1.1rem;
  border-radius: var(--radius);
  border: 1.5px dashed var(--color-border-strong);
  background: var(--color-bg-muted);
  color: var(--color-text-muted);
  transition: border-color 0.12s ease, background 0.12s ease;
}

.media-upload.is-over {
  border-color: var(--color-accent);
  background: var(--color-accent-soft);
}

.media-upload__hint {
  margin-top: 0.15rem;
  font-size: 0.75rem;
}
</style>
