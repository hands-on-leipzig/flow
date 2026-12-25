<script setup lang="ts">
/** Admins only: set another time to check the schedule in the Cockpit. */
import {ref, watch} from 'vue'

defineOptions({name: 'CockpitTestClock'})

export type TestClock = {test_time: string, test_day: number}

const props = defineProps<{
  modelValue: TestClock | null
  days: number
  /** Time to start with when the test clock is switched on (HH:MM). */
  startTime: string
}>()

const emit = defineEmits<{'update:modelValue': [value: TestClock | null]}>()

const on = ref(!!props.modelValue)
const time = ref(props.modelValue?.test_time ?? '')
const day = ref(props.modelValue?.test_day ?? 1)

watch(on, (next) => {
  if (next && !time.value && /^\d{2}:\d{2}$/.test(props.startTime)) time.value = props.startTime
}, {flush: 'sync'})

watch(() => props.days, (next) => {
  if (day.value > next) day.value = 1
})

watch([on, time, day], () => {
  const active = on.value && /^\d{2}:\d{2}$/.test(time.value)
  emit('update:modelValue', active ? {test_time: time.value, test_day: day.value} : null)
})
</script>

<template>
  <fieldset
      class="cp-test glass-card liquid-surface-inner"
      title="Admin: Uhr verstellen, um den Zeitplan zu prüfen"
  >
    <legend class="sr-only">Test-Uhr, nur für Admins</legend>
    <i class="bi bi-shield-lock cp-test__mark" aria-hidden="true"/>
    <label class="cp-test__label">
      <input v-model="on" type="checkbox">
      Test-Uhr
    </label>
    <template v-if="on">
      <input v-model="time" type="time" class="glass-input glass-input--sm" aria-label="Test-Uhrzeit">
      <select
          v-if="days > 1"
          v-model.number="day"
          class="glass-input glass-input--sm"
          aria-label="Test-Tag"
      >
        <option v-for="n in days" :key="n" :value="n">Tag {{ n }}</option>
      </select>
    </template>
  </fieldset>
</template>

<style scoped>
.cp-test {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  margin: 0;
  padding: 0.4rem 0.75rem;
}

.cp-test__mark {
  color: var(--color-text-muted);
}

.cp-test__label {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  font-size: 0.875rem;
  font-weight: 600;
  white-space: nowrap;
  color: var(--color-text-muted);
}
</style>
