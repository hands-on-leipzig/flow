import {inject, nextTick, onMounted, onUnmounted, ref, watch, type Ref} from "vue";
import {HOLD_SECONDS, SCROLL_EM_PER_SECOND} from "./scrollPace";
import {slideSecondsKey} from "./slideSeconds";

type Fitted = {
  /** What has to scroll, and how far. */
  scrolls: {element: HTMLElement, px: number}[],
  /** Letter size, which sets the pace. */
  emPx: number,
};

/**
 * Waits at the top, scrolls down and stays there for the display time of the slide.
 * Lists side by side scroll at the same pace; the display time starts when the longest one has arrived.
 */
export function useScrollThenHold(options: {
  wrapper: Ref<HTMLElement | null>,
  /** Sets the letter size and measures. */
  fit: () => Fitted,
  active: () => boolean,
  paused: () => boolean,
  /** Another shape changes the height, so it starts from the top. */
  shape: () => string,
  onDone: () => void,
}) {
  const slideSeconds = inject(slideSecondsKey, ref(15));
  let animations: Animation[] = [];
  let startNo = 0;

  function clear() {
    animations.forEach((animation) => animation.cancel());
    animations = [];
  }

  async function start() {
    const no = ++startNo;
    clear();
    await nextTick();
    await document.fonts.ready;
    if (no !== startNo || !options.wrapper.value) return;

    const {scrolls, emPx} = options.fit();
    if (!options.active()) return;
    const secondsFor = (px: number) => px / (emPx * SCROLL_EM_PER_SECOND);
    animations = scrolls.filter(({px}) => px > 0).map(({element, px}) => element.animate(
        [{transform: 'translateY(0)'}, {transform: `translateY(${-px}px)`}],
        {delay: HOLD_SECONDS * 1000, duration: secondsFor(px) * 1000, fill: 'both'},
    ));
    const longest = Math.max(0, ...scrolls.map(({px}) => px));
    const untilEnd = longest > 0 ? HOLD_SECONDS + secondsFor(longest) : 0;
    // Moves nothing, but pauses together with the scrolling.
    const clock = options.wrapper.value.animate([], {duration: (untilEnd + slideSeconds.value) * 1000});
    clock.onfinish = options.onDone;
    animations.push(clock);
    if (options.paused()) animations.forEach((animation) => animation.pause());
  }

  watch(options.paused, (paused) => animations.forEach((animation) => {
    // A list that has already arrived stays out of it; playing it again would start it over.
    if (paused && animation.playState === 'running') animation.pause();
    else if (!paused && animation.playState === 'paused') animation.play();
  }));
  watch([options.shape, options.active, slideSeconds], start);

  let observer: ResizeObserver | null = null;
  let measured = '';
  onMounted(() => {
    // Also fires at the start and when a hidden slide is shown.
    observer = new ResizeObserver(([entry]) => {
      const {width, height} = entry.contentRect;
      const size = `${Math.round(width)}x${Math.round(height)}`;
      if (!height || size === measured) return;
      measured = size;
      start();
    });
    observer.observe(options.wrapper.value!);
  });
  onUnmounted(() => {
    startNo++;
    observer?.disconnect();
    clear();
  });

  return {start};
}
