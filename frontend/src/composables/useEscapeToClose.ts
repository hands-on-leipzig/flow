import {onBeforeUnmount, watch, type WatchSource} from 'vue'

/** Close functions of the open dialogs, the topmost last. */
const openDialogs: (() => void)[] = []

function onKeydown(event: KeyboardEvent) {
  if (event.key !== 'Escape' || event.defaultPrevented) return
  event.preventDefault()
  openDialogs[openDialogs.length - 1]?.()
}

/** Close a dialog with Escape, wherever the focus is. With several open, only the topmost one closes. */
export function useEscapeToClose(isOpen: WatchSource<boolean>, close: () => void) {
  const entry = () => close()

  function remove() {
    const index = openDialogs.indexOf(entry)
    if (index === -1) return
    openDialogs.splice(index, 1)
    if (!openDialogs.length) document.removeEventListener('keydown', onKeydown)
  }

  watch(
    isOpen,
    (open) => {
      remove()
      if (!open) return
      if (!openDialogs.length) document.addEventListener('keydown', onKeydown)
      openDialogs.push(entry)
    },
    {immediate: true},
  )
  onBeforeUnmount(remove)
}
