import {watch, type Ref} from 'vue'
import {useRoute} from 'vue-router'

/** Query of a link that opens a list with „Antworten unvollständig“ switched on. */
export const INCOMPLETE_FILTER_QUERY = {filter: 'unvollstaendig'}

/**
 * Switches the list's filter on when the page is opened through such a link, and off again when a
 * page that stayed mounted is opened from the menu. A filter the user set is left alone.
 */
export function useIncompleteFilterLink(routeName: string, filter: Ref<boolean>, onOpen?: () => void) {
  const route = useRoute()
  let setByLink = false

  watch(() => route.fullPath, () => {
    if (route.name !== routeName) return
    if (route.query.filter === INCOMPLETE_FILTER_QUERY.filter) {
      onOpen?.()
      filter.value = true
      setByLink = true
    } else if (setByLink) {
      filter.value = false
      setByLink = false
    }
  }, {immediate: true})
}
