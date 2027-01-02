import {onScopeDispose, ref, type Ref} from 'vue';
import axios from 'axios';

/** What all slides of an event share. Images are missing when the season has none. */
export type SlideFrameData = {
  background: string | null
  season_logo: string | null
  /** Logos of the event, chosen by the organiser. */
  logos: string[]
  /** QR code of the online schedule. */
  qr_code?: string | null
};

const REFRESH_MS = 60 * 1000;
const EMPTY: SlideFrameData = {background: null, season_logo: null, logos: []};

type Entry = {data: Ref<SlideFrameData>, users: number, load: () => void, timer?: ReturnType<typeof setInterval>};
const entries = new Map<number, Entry>();

/** Loaded once per event for all slides on the page, and again every minute. After an error the last data stays. */
export function useSlideFrame(eventId: number): Ref<SlideFrameData> {
  let entry = entries.get(eventId);
  if (!entry) {
    const data = ref<SlideFrameData>(EMPTY);
    const load = () => axios.get(`/carousel/${eventId}/frame`)
        .then((response) => { data.value = response.data; })
        .catch((e) => console.error('Slide frame could not be loaded:', e));
    entry = {data, users: 0, load};
    entries.set(eventId, entry);
  }
  const used = entry;
  if (used.users++ === 0) {
    used.load();
    used.timer = setInterval(used.load, REFRESH_MS);
  }
  onScopeDispose(() => {
    if (--used.users === 0) clearInterval(used.timer);
  });
  return used.data;
}

/** After a change that the slides on this page should show at once. */
export function reloadSlideFrame(eventId: number) {
  entries.get(eventId)?.load();
}
