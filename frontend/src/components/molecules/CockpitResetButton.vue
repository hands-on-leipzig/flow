<script setup lang="ts">
/** "Alles zurücksetzen" for the Cockpit: what was entered on the day or in a dry run. */
import {computed, ref} from 'vue'
import axios from 'axios'
import ConfirmationModal from '@/components/molecules/ConfirmationModal.vue'
import {showGlassToast} from '@/composables/useGlassToast'

defineOptions({name: 'CockpitResetButton'})

const props = defineProps<{
  event: { id: number, date?: string | null, days?: number | string | null }
}>()
const emit = defineEmits<{ done: [] }>()

const open = ref(false)
const busy = ref(false)
const attendance = ref(true)

const isEventDay = computed(() => {
  if (!open.value || !props.event.date) return false
  const today = new Date().toLocaleDateString('sv-SE', {timeZone: 'Europe/Berlin'})
  const passed = (Date.parse(today) - Date.parse(props.event.date.slice(0, 10))) / 86_400_000
  return passed >= 0 && passed < Math.max(1, Number(props.event.days) || 1)
})

function ask() {
  attendance.value = true
  open.value = true
}

async function reset() {
  if (busy.value) return
  busy.value = true
  try {
    await axios.post(`/events/${props.event.id}/cockpit/reset`, {attendance: attendance.value})
    open.value = false
    showGlassToast('Cockpit zurückgesetzt.', 'success')
    emit('done')
  } catch {
    showGlassToast('Zurücksetzen fehlgeschlagen.', 'error')
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="cp-reset">
    <button type="button" class="glass-btn-secondary glass-btn--sm" @click="ask">
      Alles zurücksetzen
    </button>
    <span class="cp-reset__hint">Zum Beispiel nach Tests</span>

    <ConfirmationModal
        :show="open"
        type="danger"
        title="Cockpit zurücksetzen?"
        message="Das lässt sich nicht rückgängig machen."
        confirm-text="Zurücksetzen"
        cancel-text="Abbrechen"
        :disable-confirm-button="busy"
        :close-on-backdrop="false"
        @confirm="reset"
        @cancel="open = false"
    >
      <div class="cp-reset__details">
        <p v-if="isEventDay" class="glass-alert-error !mb-0" role="alert">
          Die Veranstaltung ist heute. Alles, was bisher eingegeben wurde, geht verloren.
        </p>
        <div>
          <p class="cp-reset__label">Wird gelöscht:</p>
          <ul>
            <li>Teams „Auf der Bühne“, auch im Online-Zeitplan</li>
            <li>Freigaben der Ergebnisse, die Ergebnisse selbst bleiben. Ist die Automatik an, werden fertige Runden wieder sichtbar.</li>
            <li>Sichtbarkeit der freiwilligen Teams, die Zuordnung selbst bleibt</li>
          </ul>
        </div>
        <label class="cp-reset__choice">
          <input v-model="attendance" type="checkbox">
          <span>Auch Eingecheckt, No-Show und Notizen vom Empfang löschen. Das gilt auch für die Check-In App.</span>
        </label>
        <p>Verschobene Zeiten bleiben verschoben.</p>
      </div>
    </ConfirmationModal>
  </div>
</template>

<style scoped>
.cp-reset {
  display: flex;
  align-items: center;
  gap: 0.75rem;
}

.cp-reset__hint {
  font-size: 0.8rem;
  color: var(--color-text-muted);
}

.cp-reset__details {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  margin: -0.75rem 0 1.5rem;
  text-align: left;
  font-size: 0.875rem;
  color: var(--color-text);
}

.cp-reset__details p {
  margin: 0;
}

.cp-reset__details ul {
  margin: 0.25rem 0 0;
  padding-left: 1.25rem;
  list-style: disc;
}

.cp-reset__label {
  font-weight: 650;
}

.cp-reset__choice {
  display: flex;
  align-items: flex-start;
  gap: 0.5rem;
  cursor: pointer;
}

.cp-reset__choice input {
  flex-shrink: 0;
  margin-top: 0.15rem;
}
</style>
