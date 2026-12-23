<script setup lang="ts">
import {onMounted, ref, watch} from 'vue'
import axios from 'axios'
import {SCOR_RIGHTS, noScorRights, scorRightLabels, type ScorRights} from '@/constants/scorRights'

const props = defineProps<{eventId: number | null}>()

type Account = ScorRights & {
  id: number
  username: string
}

const accounts = ref<Account[]>([])
const username = ref('')
const rights = ref({...noScorRights(), can_scor_referee: true})
const busy = ref(false)
const notice = ref('')
const password = ref('')
// Per event a FLOW admin decides whether the regional partner creates these accounts or they come centrally.
const central = ref(false)
const canCreate = ref(true)
const canConfigure = ref(false)

async function load() {
  if (!props.eventId) {
    accounts.value = []
    return
  }
  try {
    const {data} = await axios.get(`/scor/events/${props.eventId}/local-accounts`)
    accounts.value = data.accounts || []
    central.value = !!data.central
    canCreate.value = data.can_create !== false
    canConfigure.value = !!data.can_configure
  } catch {
    accounts.value = []
    canCreate.value = false
    canConfigure.value = false
  }
}

async function setCentral(value: boolean) {
  if (!props.eventId) return
  busy.value = true
  notice.value = ''
  try {
    const {data} = await axios.put(`/admin/scor/events/${props.eventId}/local-accounts-mode`, {central: value})
    central.value = !!data.central
  } catch (e: any) {
    notice.value = e?.response?.data?.error || 'Speichern fehlgeschlagen.'
  } finally {
    busy.value = false
  }
}

async function create() {
  if (!props.eventId) return
  busy.value = true
  notice.value = ''
  password.value = ''
  try {
    const {data} = await axios.post(`/scor/events/${props.eventId}/local-accounts`, {
      username: username.value,
      ...rights.value,
    })
    password.value = data.password
    notice.value = `${data.username} ist angelegt. Das Passwort gilt nur für SCORE und wird nur jetzt angezeigt.`
    username.value = ''
    await load()
  } catch (e: any) {
    notice.value = e?.response?.data?.error || 'Anlegen fehlgeschlagen.'
  } finally {
    busy.value = false
  }
}

async function reset(account: Account) {
  if (!props.eventId) return
  busy.value = true
  notice.value = ''
  password.value = ''
  try {
    const {data} = await axios.post(`/scor/events/${props.eventId}/local-accounts/${account.id}/password`)
    password.value = data.password
    notice.value = `Neues Passwort für ${data.username}. Es wird nur jetzt angezeigt.`
  } catch (e: any) {
    notice.value = e?.response?.data?.error || 'Passwort fehlgeschlagen.'
  } finally {
    busy.value = false
  }
}

function rightsText(account: Account) {
  return scorRightLabels(account).join(', ')
}

watch(() => props.eventId, () => {
  void load()
})

onMounted(() => {
  void load()
})
</script>

<template>
  <div class="space-y-3">
    <h3 class="text-sm font-bold">Lokale SCORE-Konten</h3>
    <p class="text-xs text-[var(--color-text-muted)]">
      Namen wie Schiri Chur. Ein Konto kann auf mehreren Geräten gleichzeitig angemeldet sein. Das Konto bleibt in SCORE und gilt nicht für HERO.
    </p>
    <fieldset v-if="canConfigure" class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm" :disabled="busy">
      <legend class="text-xs font-semibold text-[var(--color-text-subtle)] mb-1">Wer legt die Konten an?</legend>
      <label class="inline-flex items-center gap-1.5">
        <input type="radio" :checked="!central" @change="setCentral(false)"/> Regionalpartner
      </label>
      <label class="inline-flex items-center gap-1.5">
        <input type="radio" :checked="central" @change="setCentral(true)"/> Zentral durch FLOW-Admin
      </label>
    </fieldset>
    <p v-if="!canCreate" class="text-xs text-[var(--color-text-muted)]">
      Die SCORE-Konten für diese Veranstaltung legt der FLOW-Admin zentral an. Die Zugangsdaten bekommst du von dort.
    </p>
    <div v-if="canCreate" class="flex flex-wrap items-center gap-2">
      <input v-model="username" class="glass-input !py-2 !text-sm" placeholder="Schiri Chur" @keydown.enter.prevent="create"/>
      <label v-for="right in SCOR_RIGHTS" :key="right.key" class="inline-flex items-center gap-1.5 text-sm">
        <input v-model="rights[right.key]" type="checkbox"/> {{ right.label }}
      </label>
      <button type="button" class="glass-btn-accent !px-3 !py-2 !text-sm" :disabled="busy" @click="create">Konto anlegen</button>
    </div>
    <p v-if="notice" class="text-sm">{{ notice }}</p>
    <p v-if="password" class="text-sm font-semibold">Passwort: {{ password }}</p>
    <ul class="divide-y divide-[var(--color-border)]">
      <li v-for="account in accounts" :key="account.id" class="flex flex-wrap items-center justify-between gap-3 py-2 text-sm">
        <span><strong>{{ account.username }}</strong> <span class="text-[var(--color-text-muted)]">{{ rightsText(account) }}</span></span>
        <button v-if="canCreate" type="button" class="glass-btn-secondary !px-3 !py-1.5 !text-sm" :disabled="busy" @click="reset(account)">Neues Passwort</button>
      </li>
    </ul>
  </div>
</template>
