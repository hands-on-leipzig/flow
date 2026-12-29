import {ref} from 'vue';
import axios from 'axios';
import {showGlassToast} from '@/composables/useGlassToast';
import {shrinkImage} from '@/utils/shrinkImage';

export interface EventMedium {
  id: number
  title: string
  url: string
  /** Names of the slides that show it. */
  slides: string[]
}

/** Photos of an event for its slides. */
export function useEventMedia(eventId: () => number | undefined) {
  const media = ref<EventMedium[]>([]);
  const loaded = ref(false);
  /** Photos still to be uploaded. */
  const uploading = ref(0);

  async function load() {
    if (!eventId()) return;
    try {
      media.value = (await axios.get(`/events/${eventId()}/media`)).data;
      loaded.value = true;
    } catch (e) {
      console.error('Medien konnten nicht geladen werden:', e);
      showGlassToast('Medien konnten nicht geladen werden.', 'error');
    }
  }

  /** One after the other; resolves to those that worked. */
  async function upload(files: File[]): Promise<EventMedium[]> {
    const added: EventMedium[] = [];
    const failed: string[] = [];
    uploading.value += files.length;
    for (const file of files) {
      try {
        const form = new FormData();
        form.append('file', await shrinkImage(file));
        const {data} = await axios.post(`/events/${eventId()}/media`, form);
        media.value.unshift(data);
        added.push(data);
      } catch (e) {
        console.error('Upload fehlgeschlagen:', file.name, e);
        failed.push(file.name);
      } finally {
        uploading.value--;
      }
    }
    if (failed.length) {
      showGlassToast(`Nicht hochgeladen: ${failed.join(', ')}. Bitte als JPG oder PNG versuchen.`, 'error');
    }
    return added;
  }

  async function remove(id: number) {
    try {
      media.value = (await axios.delete(`/events/${eventId()}/media/${id}`)).data;
    } catch (e) {
      console.error('Foto konnte nicht gelöscht werden:', e);
      showGlassToast('Foto konnte nicht gelöscht werden.', 'error');
    }
  }

  return {media, loaded, uploading, load, upload, remove};
}
