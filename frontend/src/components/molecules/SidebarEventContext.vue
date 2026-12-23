<script setup lang="ts">
import {useSelectedEventContext} from '@/composables/useSelectedEventContext'
import ProgramLogo from '@/components/atoms/ProgramLogo.vue'
import {seasonLogoAlt, seasonLogoSrc} from '@/utils/images'

/** Selected event under the sidebar logo: season logo, place, program logos and date. */
const props = defineProps<{
  collapsed?: boolean
}>()

const {place, programs, date, seasonName, seasonState, seasonHint, tooltip} = useSelectedEventContext()
</script>

<template>
  <RouterLink
      to="/plan/overview"
      class="sidebar-event"
      :class="{
        'sidebar-event--collapsed': props.collapsed,
        'sidebar-event--past': seasonState === 'past',
        'sidebar-event--future': seasonState === 'future',
      }"
      :title="tooltip"
      :aria-label="`Gewählte Veranstaltung: ${tooltip}`"
  >
    <img
        :src="seasonLogoSrc(seasonName)"
        :alt="seasonLogoAlt(seasonName)"
        class="sidebar-event__season"
    />
    <span v-if="!props.collapsed" class="sidebar-event__text">
      <span class="sidebar-event__title">{{ place }}</span>
      <span class="sidebar-event__meta">
        <ProgramLogo
            v-for="program in programs"
            :key="program.first_program"
            :program="program"
            size="chip"
            decorative
        />
        <span v-if="date" class="sidebar-event__date">{{ date }}</span>
      </span>
      <span v-if="seasonHint" class="sidebar-event__hint">{{ seasonHint }}</span>
    </span>
  </RouterLink>
</template>

<style scoped>
.sidebar-event {
  display: flex;
  align-items: center;
  gap: 0.6rem;
  min-width: 0;
  padding: 0.45rem 0.6rem;
  border-radius: 0.75rem;
  color: inherit;
  text-decoration: none;
  transition: background-color 0.15s ease;
}

.sidebar-event:hover {
  background: var(--color-bg-hover);
}

.sidebar-event__season {
  flex-shrink: 0;
  width: auto;
  height: 1.6rem;
  max-width: 4.5rem;
  object-fit: contain;
}

.sidebar-event__text {
  display: flex;
  flex-direction: column;
  min-width: 0;
  line-height: 1.25;
}

.sidebar-event__title {
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
  font-size: 0.85rem;
  font-weight: 600;
  color: var(--color-text);
}

.sidebar-event__meta {
  display: flex;
  align-items: center;
  gap: 0.25rem;
  margin-top: 0.15rem;
}

.sidebar-event__date {
  margin-left: 0.15rem;
  font-size: 0.75rem;
  font-variant-numeric: tabular-nums;
  color: var(--color-text-muted);
}

/* Outside the current season: a coloured box and a hint line make it obvious. */
.sidebar-event--past,
.sidebar-event--future {
  border: 1px solid var(--season-tone);
  background: color-mix(in srgb, var(--season-tone) 16%, transparent);
}

.sidebar-event--past:hover,
.sidebar-event--future:hover {
  background: color-mix(in srgb, var(--season-tone) 26%, transparent);
}

/* Past: dusty grey. Future: hazard yellow, with darker text for contrast. */
.sidebar-event--past {
  --season-tone: #9a968c;
  --season-text: #6b675e;
}

.sidebar-event--future {
  --season-tone: #f5c400;
  --season-text: #8a6a00;
}

.sidebar-event__hint {
  margin-top: 0.2rem;
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
  font-size: 0.7rem;
  font-weight: 600;
  color: var(--season-text);
}

.sidebar-event--collapsed {
  justify-content: center;
  padding: 0.35rem 0.25rem;
}

.sidebar-event--collapsed .sidebar-event__season {
  max-width: 100%;
  height: 1.4rem;
}
</style>
