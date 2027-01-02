import {ref} from 'vue';

/** What the overview of the slides and the editor know of each other. Both pages are never open at the same time. */

/** The slide that was open in the editor, to return to it. */
let lastEdited: {slideshowId: number, slideId: number} | null = null;
/** A save that still runs while the editor closes. */
let pendingSave: Promise<void> | null = null;

export function rememberEditedSlide(slideshowId: number, slideId: number) {
  lastEdited = {slideshowId, slideId};
}

export function rememberPendingSave(save: Promise<void>) {
  pendingSave = save;
}

/** Waits until the last changes are stored, so the overview shows them. */
export async function returnFromEditor() {
  await pendingSave;
  pendingSave = null;
  const edited = lastEdited;
  lastEdited = null;
  return edited;
}

/** The slide to insert with "Einfügen". It works in all slideshows of its event. */
export const copiedSlide = ref<{id: number, name: string, eventId: number} | null>(null);
