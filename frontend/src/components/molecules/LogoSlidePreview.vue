<script setup lang="ts">
import {computed} from 'vue';
import {Slide} from '@/models/slide';
import SlideContentRenderer from '@/components/slideTypes/SlideContentRenderer.vue';

/** Page "Logos": the real slides that show logos, with the logos as they are switched on and sorted right now. */
const props = defineProps<{ eventId: number, logos: string[] }>();

const slides = computed(() => [
  {label: 'Fußzeile', slide: Slide.createNewSlide('WelcomeSlideContent')},
  {
    label: 'Folie „Unsere Partner“',
    slide: Slide.fromObject({type: 'PartnersSlideContent', content: JSON.stringify({logos: props.logos})}),
  },
]);
</script>

<template>
  <div class="logo-slides">
    <figure v-for="{label, slide} in slides" :key="slide.type" class="logo-slides__item">
      <div class="logo-slides__slide">
        <SlideContentRenderer :slide="slide" :preview="true" :event-id="props.eventId" :footer-logos="props.logos"/>
      </div>
      <figcaption class="glass-settings-hint !mb-0">{{ label }}</figcaption>
    </figure>
  </div>
</template>

<style scoped>
.logo-slides {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(15rem, 100%), 1fr));
  gap: 0.75rem;
}

.logo-slides__item {
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
  min-width: 0;
  margin: 0;
}

.logo-slides__slide {
  aspect-ratio: 16 / 9;
  overflow: hidden;
  border: 1px solid var(--color-border);
  border-radius: var(--radius);
}
</style>
