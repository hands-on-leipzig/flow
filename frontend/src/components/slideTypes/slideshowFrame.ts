import {computed, type ComputedRef, type InjectionKey, type Ref} from 'vue';
import type {SlideshowFrame} from '@/models/slideFrame';

/** As slides were before a slideshow could decide. */
const DEFAULTS: SlideshowFrame = {show_season_logo: true, show_event_logos: true, show_qr_code: false};

/** Which logos the slides of the slideshow show unless a slide decides otherwise. */
export const slideshowFrameKey: InjectionKey<Ref<SlideshowFrame>> = Symbol('slideshowFrame');

export function slideshowFrame(slideshow: () => Partial<SlideshowFrame> | null | undefined): ComputedRef<SlideshowFrame> {
  return computed(() => ({
    show_season_logo: slideshow()?.show_season_logo ?? DEFAULTS.show_season_logo,
    show_event_logos: slideshow()?.show_event_logos ?? DEFAULTS.show_event_logos,
    show_qr_code: slideshow()?.show_qr_code ?? DEFAULTS.show_qr_code,
  }));
}
