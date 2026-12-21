import {computed, watch} from 'vue'
import {useEventStore} from '@/stores/event'
import {useAuth} from '@/composables/useAuth'
import {cleanEventName, eventDateRange, eventSeasonId, eventSeasonName, getEventTitleShort} from '@/utils/eventTitle'
import {eventPrograms} from '@/utils/eventPrograms'

/**
 * The selected event as the sidebar shows it under the logo. It is shown only when it is
 * not obvious which event the user works on: they can open more than one event in the
 * current season, or the selected event belongs to another season.
 */
export function useSelectedEventContext() {
  const eventStore = useEventStore()
  const {isAdmin} = useAuth()

  const event = computed(() => eventStore.selectedEvent)
  const title = computed(() => getEventTitleShort(event.value) || event.value?.name || 'Veranstaltung')
  /** Place only: the full title repeats the programs, which the logos already show. */
  const place = computed(() => cleanEventName(event.value) || title.value)
  const programs = computed(() => eventPrograms(event.value))
  const date = computed(() => eventDateRange(event.value))
  const seasonName = computed(() => eventSeasonName(event.value))
  const tooltip = computed(() => [title.value, seasonName.value, date.value].filter(Boolean).join(' · '))

  const otherSeason = computed(() => {
    const current = eventStore.currentSeasonId
    const own = eventSeasonId(event.value)
    return current !== null && own !== null && own !== current
  })

  // Admins can open every event of the season; no need to count them.
  const severalEvents = computed(() => isAdmin.value || (eventStore.currentSeasonEventCount ?? 0) > 1)

  const visible = computed(() => !!event.value && (otherSeason.value || severalEvents.value))

  watch(
      [() => !!event.value, isAdmin],
      ([hasEvent, admin]) => {
        if (!hasEvent) return
        // The count loads the current season id on its way.
        void (admin ? eventStore.fetchCurrentSeasonId() : eventStore.fetchCurrentSeasonEventCount())
      },
      {immediate: true},
  )

  return {visible, place, programs, date, seasonName, tooltip}
}
