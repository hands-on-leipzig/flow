import {onMounted, onUnmounted, ref} from 'vue'

/** Holds the running slide, its pages and its scrolling. Only the preview window sets it. */
export const slidesPaused = ref(false)

/** On a display the Enter key holds a slide with a table, and lets it go again. */
export function useHeldByEnter(active: () => boolean) {
  const held = ref(false)
  const onKeyDown = (event: KeyboardEvent) => {
    if (active() && event.key === 'Enter') held.value = !held.value
  }
  onMounted(() => window.addEventListener('keydown', onKeyDown))
  onUnmounted(() => window.removeEventListener('keydown', onKeyDown))
  return held
}
