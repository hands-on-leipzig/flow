<script setup lang="ts">
import {computed} from 'vue'
import {showGlassToast} from '@/composables/useGlassToast'

/** Write to one person or copy their address. Renders nothing without an address. */
const props = defineProps<{
  email: string | null | undefined
  /** Also print the address itself, as a link into the mail program. */
  showAddress?: boolean
}>()

const address = computed(() => props.email?.trim() ?? '')
const mailto = computed(() => `mailto:${address.value}`)

async function copy() {
  try {
    await navigator.clipboard.writeText(address.value)
    showGlassToast('E-Mail-Adresse kopiert', 'success')
  } catch {
    showGlassToast('E-Mail-Adresse konnte nicht kopiert werden', 'error')
  }
}
</script>

<template>
  <span v-if="address" class="email-actions">
    <a v-if="showAddress" class="email-actions__address" :href="mailto">{{ address }}</a>
    <span class="email-actions__buttons">
      <a
          class="email-actions__btn"
          :href="mailto"
          :aria-label="`E-Mail an ${address} schreiben`"
          :title="`E-Mail an ${address} schreiben`"
      >
        <i class="bi bi-envelope" aria-hidden="true"/>
      </a>
      <button
          type="button"
          class="email-actions__btn"
          :aria-label="`${address} kopieren`"
          :title="`${address} kopieren`"
          @click="copy"
      >
        <i class="bi bi-clipboard" aria-hidden="true"/>
      </button>
    </span>
  </span>
</template>

<style scoped>
.email-actions {
  display: inline-flex;
  align-items: center;
  gap: 0.25rem;
  max-width: 100%;
  vertical-align: middle;
}

.email-actions__address {
  min-width: 0;
  color: var(--color-accent);
  font-weight: 600;
  text-decoration: none;
  overflow-wrap: anywhere;
}

.email-actions__address:hover {
  text-decoration: underline;
}

.email-actions__buttons {
  display: inline-flex;
  align-items: center;
  flex-shrink: 0;
}

.email-actions__btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 1.6rem;
  height: 1.6rem;
  padding: 0;
  border: none;
  border-radius: var(--radius);
  background: transparent;
  color: var(--color-text-muted);
  font-size: 0.85rem;
  line-height: 1;
  text-decoration: none;
  cursor: pointer;
}

.email-actions__btn:hover {
  background: var(--color-accent-muted);
  color: var(--color-accent);
}
</style>
