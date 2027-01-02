<script setup lang="ts">
import {computed, onMounted, ref} from 'vue';
import axios from 'axios';
import ScreenLink from '@/components/atoms/ScreenLink.vue';
import type {EventSlideContent} from '@/models/eventSlideContent';

/**
 * Settings of the slide for the partners: which logos of the event it shows.
 * Only those switched off are stored, so a logo added later appears by itself.
 */
const props = defineProps<{
  content: EventSlideContent
  eventId: number
}>();

const emit = defineEmits<{
  update: [name: 'hiddenLogos', value: number[]]
}>();

type Logo = {id: number, title: string, url: string};
const logos = ref<Logo[] | null>(null);
const loadFailed = ref(false);

onMounted(async () => {
  try {
    const {data} = await axios.get('/logos');
    const order = (logo: any) => (logo.events ?? []).find((entry: any) => entry.id === props.eventId)?.pivot?.sort_order;
    logos.value = data.filter((logo: any) => order(logo) !== undefined).sort((a: any, b: any) => order(a) - order(b));
  } catch (e) {
    console.error('Logos could not be loaded:', e);
    loadFailed.value = true;
  }
});

const shownCount = computed(() => (logos.value ?? []).filter(({id}) => !props.content.hiddenLogos.includes(id)).length);

function toggle(id: number, on: boolean) {
  const others = props.content.hiddenLogos.filter((other) => other !== id);
  emit('update', 'hiddenLogos', on ? others : [...others, id]);
}
</script>

<template>
  <section class="se-section">
    <h3 class="se-section__title">Logos</h3>
    <p v-if="loadFailed" class="se-hint se-hint--warn">
      <i class="bi bi-exclamation-triangle"></i> Logos konnten nicht geladen werden.
    </p>
    <template v-else-if="logos">
      <p v-if="!shownCount" class="se-hint se-hint--warn">
        <i class="bi bi-exclamation-triangle"></i>
        {{ logos.length ? 'Nichts ausgewählt.' : 'Für die Veranstaltung ist kein Logo eingeschaltet.' }} Die Folie wird übersprungen.
      </p>
      <ul v-if="logos.length" class="logo-choice">
        <li v-for="logo in logos" :key="logo.id">
          <label class="logo-choice__item">
            <input type="checkbox" :checked="!content.hiddenLogos.includes(logo.id)"
                   @change="toggle(logo.id, ($event.target as HTMLInputElement).checked)"/>
            <img :src="logo.url" alt="" loading="lazy"/>
            <span>{{ logo.title || 'Ohne Namen' }}</span>
          </label>
        </li>
      </ul>
    </template>
    <ScreenLink to="/plan/publish/logos" icon/>
  </section>
</template>

<style scoped>
.logo-choice__item {
  display: flex;
  align-items: center;
  gap: 0.6rem;
  padding: 0.3rem 0;
  font-size: 0.875rem;
  cursor: pointer;
}

/* White in both modes, like on the slide. */
.logo-choice__item img {
  flex-shrink: 0;
  width: 4rem;
  height: 2.25rem;
  padding: 0.2rem;
  border-radius: 6px;
  background: #fff;
  object-fit: contain;
}

.logo-choice__item input:not(:checked) ~ * {
  opacity: 0.45;
}

.logo-choice__item span {
  min-width: 0;
  overflow-wrap: anywhere;
}
</style>
