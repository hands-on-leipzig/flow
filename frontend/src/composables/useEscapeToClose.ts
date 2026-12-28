import {onBeforeUnmount, watch, type WatchSource} from 'vue'

/** Close a dialog with Escape, wherever the focus is. */
export function useEscapeToClose(isOpen: WatchSource<boolean>, close: () => void) {
  function onKeydown(event: KeyboardEvent) {
    if (event.key !== 'Escape' || event.defaultPrevented) return
    event.preventDefault()
    close()
  }

  watch(
    isOpen,
    (open) => {
      document.removeEventListener('keydown', onKeydown)
      if (open) document.addEventListener('keydown', onKeydown)
    },
    {immediate: true},
  )
  onBeforeUnmount(() => document.removeEventListener('keydown', onKeydown))
}
