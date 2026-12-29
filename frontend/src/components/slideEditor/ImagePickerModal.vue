<script setup lang="ts">
import {computed, ref} from 'vue';

export interface PickerImage {
  title?: string
  url: string
  /** Heading the image is listed under. */
  group?: string
  /** Marks a QR code that FLOW keeps up to date. */
  qr?: 'plan' | 'wifi'
}

const props = defineProps<{
  title: string
  images: PickerImage[]
  /** Shown if there is nothing to choose from. */
  empty?: string
}>();

const emit = defineEmits<{
  pick: [image: PickerImage]
  close: []
}>();

// Not every season has every image.
const missing = ref(new Set<string>());

const groups = computed(() => {
  const result = new Map<string, PickerImage[]>();
  for (const image of props.images) {
    if (missing.value.has(image.url)) continue;
    const name = image.group ?? '';
    result.set(name, [...(result.get(name) ?? []), image]);
  }
  return [...result].map(([name, images]) => ({name, images}));
});
</script>

<template>
  <Teleport to="body">
    <div class="glass-scrim fixed inset-0 z-50 flex items-center justify-center p-4" @click.self="emit('close')"
         @keydown.esc="emit('close')">
      <div class="glass-modal glass-modal-lg w-full max-w-3xl">
        <div class="glass-modal-header flex items-center justify-between gap-3">
          <h2 class="text-lg font-semibold">{{ title }}</h2>
          <button type="button" class="text-2xl leading-none opacity-80 hover:opacity-100" title="Schließen"
                  @click="emit('close')">&times;
          </button>
        </div>

        <slot/>

        <div class="picker-groups">
          <section v-for="group in groups" :key="group.name">
            <h3 v-if="group.name" class="picker-group">{{ group.name }}</h3>
            <div class="picker-grid">
              <button v-for="(img, index) in group.images" :key="img.url + index" type="button"
                      class="picker-grid__item" :title="img.title" @click="emit('pick', img)">
                <span class="picker-grid__thumb">
                  <img :src="img.url" :alt="img.title ?? ''" loading="lazy" @error="missing.add(img.url)"/>
                </span>
                <span class="picker-grid__title">{{ img.title }}</span>
              </button>
            </div>
          </section>
          <p v-if="empty && !groups.length" class="picker-empty">{{ empty }}</p>
        </div>

        <div class="glass-modal-footer flex items-center justify-between gap-3">
          <slot name="footer"><span></span></slot>
          <button type="button" class="glass-btn-secondary" @click="emit('close')">Abbrechen</button>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.picker-groups {
  max-height: 55vh;
  overflow-y: auto;
}

.picker-group {
  margin: 0.5rem 0.25rem 0.25rem;
  font-size: 0.8rem;
  font-weight: 600;
}

.picker-empty {
  padding: 1rem 0.25rem;
  color: var(--color-text-muted);
  font-size: 0.875rem;
}

.picker-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(8.5rem, 1fr));
  gap: 0.75rem;
  padding: 0.25rem;
}

.picker-grid__item {
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
  padding: 0.5rem;
  border-radius: 12px;
  border: 1px solid transparent;
  text-align: center;
  transition: background 0.12s ease, border-color 0.12s ease, transform 0.08s ease-out;
}

.picker-grid__item:hover {
  background: var(--color-bg-hover);
  border-color: var(--color-accent-muted);
  transform: translateY(-1px);
}

.picker-grid__thumb {
  display: flex;
  align-items: center;
  justify-content: center;
  aspect-ratio: 4 / 3;
  padding: 0.5rem;
  border-radius: 8px;
  background: repeating-conic-gradient(#f1f5f9 0% 25%, #ffffff 0% 50%) 50% / 16px 16px;
  box-shadow: inset 0 0 0 1px var(--color-border-strong);
}

.picker-grid__thumb img {
  max-width: 100%;
  max-height: 100%;
  object-fit: contain;
}

.picker-grid__title {
  font-size: 0.75rem;
  color: var(--color-text-muted);
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
}
</style>
