<template>
  <Teleport to="body">
    <div
        v-if="show"
        class="glass-scrim fixed inset-0 z-[11000] flex items-center justify-center"
        @click.stop="handleBackdropClick"
        @keydown.tab="keepFocusInside"
    >
      <div
          ref="dialogRef"
          class="glass-modal max-h-[calc(100dvh-2rem)] overflow-y-auto"
          :class="{'!max-w-lg': $slots['extra-action']}"
          role="alertdialog"
          aria-modal="true"
          :aria-labelledby="titleId"
          :aria-describedby="messageId"
          tabindex="-1"
          @click.stop
      >
        <div class="flex items-center mb-4">
          <div class="flex-shrink-0 w-10 h-10 mx-auto rounded-full flex items-center justify-center" :class="iconBgClass">
            <svg v-if="type === 'danger'" class="w-6 h-6 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L3.732 16.5c-.77.833.192 2.5 1.732 2.5z"></path>
            </svg>
            <svg v-else-if="type === 'warning'" class="w-6 h-6 text-yellow-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L3.732 16.5c-.77.833.192 2.5 1.732 2.5z"></path>
            </svg>
            <svg v-else class="w-6 h-6 text-[var(--color-accent)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
            </svg>
          </div>
        </div>

        <div class="text-center">
          <h3 :id="titleId" class="text-lg font-medium text-[var(--color-text)] mb-2">
            {{ title }}
          </h3>
          <p :id="messageId" class="text-sm text-[var(--color-text-muted)] mb-6 whitespace-pre-line">
            {{ message }}
          </p>
          <slot/>

          <div class="flex flex-wrap gap-3 justify-center">
            <button
                ref="cancelBtnRef"
                type="button"
                class="glass-btn-secondary"
                @click="handleCancel"
            >
              {{ cancelText }}
            </button>
            <!-- A second answer next to the confirm button -->
            <slot name="extra-action"/>
            <button
                ref="confirmBtnRef"
                type="button"
                :class="confirmButtonClass"
                :disabled="disableConfirmButton"
                @click="handleConfirm"
            >
              {{ confirmText }}
            </button>
          </div>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<script setup>
/**
 * Every question that has to be answered before going on: red (danger) if something gets lost, orange (info) otherwise.
 * The title asks, the message names the consequences, the confirm button names the action.
 */
import { computed, nextTick, ref, useId, watch } from 'vue'
import { useEscapeToClose } from '@/composables/useEscapeToClose'

const props = defineProps({
  show: {
    type: Boolean,
    default: false
  },
  title: {
    type: String,
    required: true
  },
  message: {
    type: String,
    required: true
  },
  type: {
    type: String,
    default: 'danger',
    validator: (value) => ['danger', 'warning', 'info'].includes(value)
  },
  confirmText: {
    type: String,
    default: 'Bestätigen'
  },
  cancelText: {
    type: String,
    default: 'Abbrechen'
  },
  /** Turn off if the dialog has inputs, so a stray click does not discard them. */
  closeOnBackdrop: {
    type: Boolean,
    default: true
  },
  disableConfirmButton: {
    type: Boolean,
    default: false
  },
})

const emit = defineEmits(['confirm', 'cancel'])
const dialogRef = ref(null)
const cancelBtnRef = ref(null)
const confirmBtnRef = ref(null)
const titleId = useId()
const messageId = useId()
let focusedBefore = null

watch(
  () => props.show,
  async (visible) => {
    if (!visible) {
      focusedBefore?.focus?.()
      focusedBefore = null
      return
    }
    focusedBefore = document.activeElement
    await nextTick()
    // Enter must not delete anything by accident.
    const harmless = props.type !== 'danger' && !props.disableConfirmButton
    ;(harmless ? confirmBtnRef : cancelBtnRef).value?.focus()
  },
  { immediate: true },
)

useEscapeToClose(() => props.show, () => emit('cancel'))

/** Tab runs in a circle within the dialog. */
function keepFocusInside(event) {
  const stops = [...dialogRef.value.querySelectorAll('button, input, textarea, select, a[href]')]
    .filter((el) => !el.disabled && (el.type !== 'radio' || el.checked || !isGroupChecked(el)))
  const first = stops[0]
  const last = stops[stops.length - 1]
  const active = document.activeElement
  if (event.shiftKey && (active === first || active === dialogRef.value)) {
    event.preventDefault()
    last.focus()
  } else if (!event.shiftKey && active === last) {
    event.preventDefault()
    first.focus()
  }
}

function isGroupChecked(radio) {
  return [...dialogRef.value.querySelectorAll('input[type="radio"]:checked')].some((el) => el.name === radio.name)
}

const iconBgClass = computed(() => {
  switch (props.type) {
    case 'danger':
      return 'bg-red-100'
    case 'warning':
      return 'bg-yellow-100'
    case 'info':
    default:
      return 'bg-[var(--color-accent-muted)]'
  }
})

const confirmButtonClass = computed(() => {
  switch (props.type) {
    case 'danger':
      return 'glass-btn-danger'
    case 'warning':
      return 'glass-btn-warn'
    case 'info':
    default:
      return 'glass-btn-accent'
  }
})

const handleConfirm = () => {
  emit('confirm')
}

const handleCancel = () => {
  emit('cancel')
}

const handleBackdropClick = () => {
  if (props.closeOnBackdrop) {
    emit('cancel')
  }
}
</script>
