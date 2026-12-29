import type {InjectionKey, Ref} from "vue";

/** Display time of the slide, for contents that start it themselves, for example after scrolling. */
export const slideSecondsKey: InjectionKey<Ref<number>> = Symbol('slideSeconds');
