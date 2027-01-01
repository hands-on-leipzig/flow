<script setup lang="ts">
import {programLogoAlt, programLogoSrc} from '@/utils/images'
import {exploreHalfDayColor} from '@/utils/exploreGroups'
import type {CockpitScheduleItem} from '@/types/cockpitSchedule'

defineOptions({name: 'CockpitScheduleList'})

defineProps<{
  items: CockpitScheduleItem[]
  showRooms: boolean
  emptyText: string
}>()

function timeLabel(item: CockpitScheduleItem): string {
  return item.start === item.end ? item.start : `${item.start} – ${item.end}`
}
</script>

<template>
  <p v-if="!items.length" class="cp-schedule__empty">{{ emptyText }}</p>
  <ul v-else class="cp-schedule">
    <li v-for="item in items" :key="item.id" class="cp-schedule__item">
      <img
          v-if="item.program_id"
          class="cp-schedule__logo"
          :src="programLogoSrc({logo_stem: item.logo_stem, name: item.program_name})"
          :alt="programLogoAlt({logo_stem: item.logo_stem, name: item.program_name})"
      >
      <i v-else class="bi bi-intersect cp-schedule__joint" role="img" aria-label="Übergreifend" title="Übergreifend"/>
      <span
          v-if="exploreHalfDayColor(item.explore_group)"
          class="cp-schedule__stripe"
          :style="{background: exploreHalfDayColor(item.explore_group)}"
          aria-hidden="true"
      />
      <div class="cp-schedule__text">
        <div class="cp-schedule__line">
          <span class="cp-schedule__name">{{ item.name }}</span>
          <span class="cp-schedule__time">{{ timeLabel(item) }}</span>
        </div>
        <p v-if="showRooms" class="cp-schedule__rooms">
          {{ item.rooms.length ? item.rooms.join(', ') : 'Kein Raum zugeordnet' }}
        </p>
      </div>
    </li>
  </ul>
</template>

<style scoped>
.cp-schedule {
  list-style: none;
  margin: 0;
  padding: 0;
}

.cp-schedule__item {
  display: flex;
  align-items: flex-start;
  gap: 0.65rem;
  padding: 0.5rem 0;
  border-top: 1px solid var(--color-border);
}

.cp-schedule__item:first-child {
  border-top: 0;
}

.cp-schedule__logo {
  width: 1.75rem;
  height: 1.5rem;
  object-fit: contain;
  flex-shrink: 0;
}

.cp-schedule__joint {
  width: 1.75rem;
  flex-shrink: 0;
  text-align: center;
  font-size: 1.1rem;
  line-height: 1.5rem;
  color: var(--color-text-muted);
}

.cp-schedule__stripe {
  align-self: stretch;
  width: 0.25rem;
  border-radius: 2px;
  flex-shrink: 0;
}

.cp-schedule__text {
  flex: 1;
  min-width: 0;
}

.cp-schedule__line {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: 0 0.75rem;
}

.cp-schedule__name {
  font-weight: 600;
  color: var(--color-text);
  overflow-wrap: anywhere;
}

.cp-schedule__time {
  color: var(--color-text-muted);
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.cp-schedule__rooms,
.cp-schedule__empty {
  margin: 0.1rem 0 0;
  font-size: 0.875rem;
  color: var(--color-text-muted);
}
</style>
