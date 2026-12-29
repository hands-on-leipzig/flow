import {onMounted, onUnmounted, ref, type Ref} from "vue";

const REFRESH_MS = 5 * 60 * 1000;

/** Loads at the start and on a display again every few minutes. After an error the last data stays. */
export function useRefreshed<T>(load: () => Promise<T>, preview: boolean): Ref<T | null> {
  const data = ref(null) as Ref<T | null>;
  let timer: ReturnType<typeof setInterval> | undefined;
  const refresh = async () => {
    try {
      data.value = await load();
    } catch (e) {
      console.error('Slide data could not be loaded:', e);
    }
  };
  onMounted(() => {
    refresh();
    if (!preview) timer = setInterval(refresh, REFRESH_MS);
  });
  onUnmounted(() => clearInterval(timer));
  return data;
}
