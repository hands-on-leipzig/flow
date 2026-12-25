<script setup lang="ts">
/**
 * The one cross-reference to another FLOW page. The text is always the menu path
 * („Vor Ort → WLAN“) and comes from constants/planNav.
 *
 * In a sentence: <ScreenLink to="/plan/rooms"/>. On its own: add `icon`.
 * Only for planner pages; public pages and the phone apps must not show it.
 */
import {computed} from 'vue'
import {RouterLink} from 'vue-router'
import {planScreen} from '@/constants/planNav'
import {usePlanNavConditions} from '@/composables/usePlanNavConditions'

defineOptions({name: 'ScreenLink'})

const props = defineProps<{
  to: string | {path: string; query?: Record<string, string>}
  /** Stands alone: with the icon from the menu. */
  icon?: boolean
  /** Way back from a page that is not in the menu: arrow and page name. */
  back?: boolean
  newTab?: boolean
}>()

const {conditions} = usePlanNavConditions()

const path = computed(() => (typeof props.to === 'string' ? props.to : props.to.path))
const screen = computed(() => planScreen(path.value))
const text = computed(() => {
  if (!screen.value) return path.value
  return props.back ? screen.value.name : screen.value.label
})
/** Pages this event does not have are named, not linked. */
const available = computed(() => !screen.value?.condition || conditions.value[screen.value.condition])
</script>

<template>
  <!-- Text directly in the link: glass resets font-weight on every nested element. -->
  <RouterLink
      v-if="available"
      :to="to"
      :target="newTab ? '_blank' : undefined"
      :rel="newTab ? 'noopener' : undefined"
      class="glass-settings-hint-link"
      :class="{'screen-link--alone': icon || back}"
  ><i v-if="back" class="bi bi-arrow-left" aria-hidden="true"/><i v-else-if="icon && screen" class="bi" :class="screen.icon" aria-hidden="true"/>{{ text }}<i v-if="newTab" class="bi bi-box-arrow-up-right screen-link__tab" role="img" aria-label="öffnet in neuem Tab"/></RouterLink>
  <span v-else>{{ text }}</span>
</template>

<style scoped>
.screen-link--alone {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  font-size: 0.875rem;
  line-height: 1.3;
}

.screen-link__tab {
  margin-left: 0.3em;
  font-size: 0.85em;
}

.screen-link--alone .screen-link__tab {
  margin-left: 0;
}
</style>
