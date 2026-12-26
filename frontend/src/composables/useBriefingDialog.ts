/**
 * Ablauf > Briefings: the list on the left opens the dialog that takes the preview's place on the right.
 */
import { computed, ref } from 'vue'
import axios from 'axios'

export type BriefingProgram = {
  id: number
  name: string
  display_name: string | null
  color_hex: string | null
}

export type Briefing = {
  program_id: number
  role: 'coach' | 'judge' | 'referee'
  /** Parameter names. */
  duration: string
  distance: string
  can_flip: boolean
}

export type Opening = {
  code: string
  label: string
  start: string
  duration_min: number
  programs: BriefingProgram[]
  briefings: Briefing[]
}

const openings = ref<Opening[]>([])
const openCode = ref<string | null>(null)
const errorMessage = ref<string | null>(null)
const loading = ref(false)

const openOpening = computed(() => openings.value.find((o) => o.code === openCode.value) ?? null)

async function loadOpenings(planId: number | null) {
  if (!planId) {
    openings.value = []
    return
  }
  loading.value = true
  try {
    const response = await axios.get(`/plans/${planId}/briefings`)
    openings.value = response.data.openings ?? []
    errorMessage.value = response.data.error ?? null
  } catch (error) {
    console.error('Failed to fetch briefings:', error)
    openings.value = []
    errorMessage.value = 'Die Briefings konnten nicht geladen werden.'
  } finally {
    loading.value = false
  }
}

function closeBriefingDialog() {
  openCode.value = null
}

export function useBriefingDialog() {
  return {
    openings,
    openCode,
    openOpening,
    errorMessage,
    loading,
    loadOpenings,
    closeBriefingDialog,
  }
}

/** "2027-01-17 09:00:00" → minutes of the day. */
export function minutesOfDay(start: string): number {
  const match = start.match(/(\d{2}):(\d{2})(?::\d{2})?$/)
  return match ? Number(match[1]) * 60 + Number(match[2]) : 0
}

export function clockTime(minutes: number): string {
  const wrapped = ((minutes % 1440) + 1440) % 1440
  return `${String(Math.floor(wrapped / 60)).padStart(2, '0')}:${String(wrapped % 60).padStart(2, '0')}`
}
