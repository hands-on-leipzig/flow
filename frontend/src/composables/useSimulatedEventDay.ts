import {computed} from 'vue'
import {useAdminInlineVisibility} from '@/composables/useAdminInlineVisibility'
import {useEventStore} from '@/stores/event'
import {useNoticeStore} from '@/stores/notice'

/**
 * True while an admin has set "Heute" (NoticePane) to a day of the selected event.
 * It can only add an event day: on the real one the server decides.
 */
export function useSimulatedEventDay() {
  const {showAdminInline} = useAdminInlineVisibility()
  const eventStore = useEventStore()
  const noticeStore = useNoticeStore()

  return computed(() => {
    const today = noticeStore.simulatedToday
    const event = eventStore.selectedEvent
    const first = event?.date ? String(event.date).slice(0, 10) : ''
    if (!showAdminInline.value || !today || !first) return false
    const day = Math.round((Date.parse(today) - Date.parse(first)) / 86_400_000)
    return day >= 0 && day < Math.max(1, Number(event?.days) || 1)
  })
}
