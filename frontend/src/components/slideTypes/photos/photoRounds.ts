import type {SlidePhoto} from "@/models/photosSlideContent";

/** So that many photos do not hold up the slideshow; the next time it goes on with the others. */
const PER_ROUND = 8;

/** Photos already shown on this display, by slide. Outlives the slide, which is built anew when photos are added. */
const shown = new Map<string, Set<number>>();

/**
 * Photos nobody has seen yet come first, so new ones appear soon. After all were shown it starts over.
 * If fewer than `atLeast` are left, others fill up the round.
 */
export function nextRound(key: string, photos: SlidePhoto[], atLeast: number): SlidePhoto[] {
  const seen = shown.get(key) ?? new Set();
  shown.set(key, seen);
  if (photos.every((photo) => seen.has(photo.id))) seen.clear();
  const unseen = photos.filter((photo) => !seen.has(photo.id)).slice(0, PER_ROUND);
  const others = photos.filter((photo) => !unseen.includes(photo));
  return [...unseen, ...others.slice(0, Math.max(0, atLeast - unseen.length))];
}

export function markShown(key: string, photos: SlidePhoto[]) {
  photos.forEach((photo) => shown.get(key)?.add(photo.id));
}
