import type {InjectionKey, Ref} from "vue";

/** For a live stream the slides have no background; the streaming software adds its own. */
export const livestreamKey: InjectionKey<Ref<boolean>> = Symbol('livestream');
