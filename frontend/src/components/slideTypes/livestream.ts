import type {InjectionKey, Ref} from "vue";

/** For a live stream the slides have no background and no logos of the event; the streaming software adds its own. */
export const livestreamKey: InjectionKey<Ref<boolean>> = Symbol('livestream');
