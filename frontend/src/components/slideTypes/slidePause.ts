import {ref} from 'vue'

/** Holds the running slide, its pages and its scrolling. Only the preview window sets it. */
export const slidesPaused = ref(false)
