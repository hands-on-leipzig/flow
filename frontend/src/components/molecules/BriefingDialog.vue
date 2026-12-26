<script setup lang="ts">
/**
 * One opening with its briefings: box height and distance stand for minutes. Changes stay local until saved.
 */
import { computed, reactive, watch } from 'vue'
import { clockTime, minutesOfDay, type Briefing, type Opening } from '@/composables/useBriefingDialog'
import { useScheduleWorkspace } from '@/composables/useScheduleWorkspace'
import { isParameterChangedFromDefault } from '@/utils/parameterDefault'

const props = defineProps<{ opening: Opening }>()
const emit = defineEmits<{ (e: 'close'): void }>()

const { parameters, isGenerating, saveParamsAndGenerate } = useScheduleWorkspace()

const PX_PER_MINUTE = 4
const ROLE_LABELS: Record<Briefing['role'], string> = {
  coach: 'Coach:innen',
  judge: 'Jury',
  referee: 'Schiedsrichter:innen',
}

const paramByName = computed(() => Object.fromEntries(parameters.value.map((p) => [p.name, p])))

/** A box needs both of its parameters; a missing one would make its buttons lie. */
const briefings = computed(() =>
  props.opening.briefings.filter((b) => paramByName.value[b.duration] && paramByName.value[b.distance]),
)

const draft = reactive<Record<string, number>>({})
// The parameters may arrive after the dialog opens; values already being edited stay.
watch(
  briefings,
  (list) => {
    for (const briefing of list) {
      for (const name of [briefing.duration, briefing.distance]) {
        draft[name] ??= Number(paramByName.value[name].value)
      }
    }
  },
  { immediate: true },
)

const opensAt = computed(() => minutesOfDay(props.opening.start))
const endsAt = computed(() => opensAt.value + props.opening.duration_min)

function limits(name: string) {
  const param = paramByName.value[name] as unknown as { min: unknown; max: unknown; step: unknown }
  return { min: Number(param.min), max: Number(param.max), step: Number(param.step) || 5 }
}

const clamp = (value: number, min: number, max: number) => Math.min(max, Math.max(min, value))

/** The distance to the opening without its sign may be this long on the side it is on. */
function gapRange(name: string, after: boolean) {
  const { min, max, step } = limits(name)
  return { min: step, max: after ? max : -min, step }
}

const boxes = computed(() =>
  briefings.value.map((briefing) => {
    const duration = draft[briefing.duration]
    const distance = draft[briefing.distance]
    const after = distance > 0
    const gap = Math.abs(distance)
    const start = after ? endsAt.value + gap : opensAt.value - gap - duration
    const program = props.opening.programs.find((p) => p.id === briefing.program_id)
    const durationRange = limits(briefing.duration)
    const range = gapRange(briefing.distance, after)

    return {
      briefing,
      key: briefing.distance + briefing.role,
      title: program?.display_name || program?.name || '',
      role: briefing.role === 'judge' && briefing.distance.startsWith('e')
        ? 'Gutachter:innen'
        : ROLE_LABELS[briefing.role],
      color: program?.color_hex ? `#${program.color_hex.replace('#', '')}` : 'var(--color-accent)',
      duration,
      gap,
      after,
      time: `${clockTime(start)}–${clockTime(start + duration)}`,
      canShorten: duration > durationRange.min,
      canLengthen: duration < durationRange.max,
      canCloser: gap > range.min,
      canFarther: gap < range.max,
      durationChanged: changed(briefing.duration),
      distanceChanged: changed(briefing.distance),
    }
  }),
)

const anyChanged = computed(() => boxes.value.some((b) => b.durationChanged || b.distanceChanged))

/** Room above and below the opening, so every column has its opening on the same line. */
function sideHeight(after: boolean) {
  const sizes = boxes.value
    .filter((b) => b.after === after)
    .map((b) => (b.duration + b.gap) * PX_PER_MINUTE)
  return sizes.length ? `${Math.max(...sizes)}px` : '0px'
}

function changed(name: string): boolean {
  const param = paramByName.value[name]
  return isParameterChangedFromDefault({ ...param, value: draft[name] })
}

function defaultOf(name: string): number {
  return Number(paramByName.value[name].default_value)
}

function changeDuration(briefing: Briefing, direction: 1 | -1) {
  const { min, max, step } = limits(briefing.duration)
  draft[briefing.duration] = clamp(draft[briefing.duration] + direction * step, min, max)
}

function changeGap(briefing: Briefing, direction: 1 | -1) {
  const distance = draft[briefing.distance]
  const after = distance > 0
  const { min, max, step } = gapRange(briefing.distance, after)
  const gap = clamp(Math.abs(distance) + direction * step, min, max)
  draft[briefing.distance] = after ? gap : -gap
}

function flip(briefing: Briefing) {
  const distance = draft[briefing.distance]
  const after = distance < 0
  const { min, max } = gapRange(briefing.distance, after)
  const gap = clamp(Math.abs(distance), min, max)
  draft[briefing.distance] = after ? gap : -gap
}

function resetToDefault() {
  for (const name of Object.keys(draft)) {
    draft[name] = defaultOf(name)
  }
}

function save() {
  const values = { ...draft }
  emit('close')
  void saveParamsAndGenerate(values)
}

const standardGap = (value: number) => `${Math.abs(value)} Min ${value > 0 ? 'danach' : 'davor'}`
</script>

<template>
  <div class="briefing-dialog">
    <header class="briefing-dialog__bar">
      <h2 class="m-0 text-lg font-bold text-[var(--color-text)]">Briefings · {{ opening.label }}</h2>
      <button type="button" class="glass-btn-secondary" :disabled="!anyChanged" @click="resetToDefault">
        <i class="bi bi-arrow-counterclockwise" aria-hidden="true"/>
        <span>Auf Standard</span>
      </button>
    </header>

    <div class="briefing-dialog__scroll">
      <p v-if="parameters.length === 0" class="text-sm text-[var(--color-text-muted)]">
        Die Briefings werden geladen …
      </p>
      <p v-else-if="boxes.length === 0" class="text-sm text-[var(--color-text-muted)]">
        Zu dieser Eröffnung gibt es keine Briefings.
      </p>
      <div v-else class="briefing-grid" :style="{ '--columns': boxes.length }">
        <template v-for="side in [false, true]" :key="String(side)">
          <div
              v-if="side"
              class="briefing-opening"
              :style="{ height: `${Math.max(48, opening.duration_min * PX_PER_MINUTE)}px` }"
          >
            <strong>{{ opening.label }}</strong>
            <span class="tabular-nums">
              {{ clockTime(opensAt) }}–{{ clockTime(endsAt) }} · {{ opening.duration_min }} Min
            </span>
          </div>
          <div
              v-for="box in boxes"
              :key="box.key"
              class="briefing-column"
              :class="side ? 'briefing-column--after' : 'briefing-column--before'"
              :style="{ minHeight: sideHeight(side) }"
          >
            <article
                v-if="box.after === side"
                class="briefing-box"
                :class="{ 'briefing-box--changed': box.durationChanged || box.distanceChanged }"
                :style="{
                  minHeight: `${box.duration * PX_PER_MINUTE}px`,
                  marginTop: side ? `${box.gap * PX_PER_MINUTE}px` : undefined,
                  marginBottom: side ? undefined : `${box.gap * PX_PER_MINUTE}px`,
                  borderTopColor: box.color,
                }"
            >
              <div class="briefing-box__title">
                <span :style="{ color: box.color }">{{ box.title }}</span> {{ box.role }}
              </div>
              <div class="tabular-nums">{{ box.time }}</div>
              <div class="tabular-nums">{{ box.duration }} Min · {{ box.gap }} Min {{ box.after ? 'danach' : 'davor' }}</div>
              <div v-if="box.durationChanged" class="briefing-box__standard">
                Standard: {{ defaultOf(box.briefing.duration) }} Min
              </div>
              <div v-if="box.distanceChanged" class="briefing-box__standard">
                Standard: {{ standardGap(defaultOf(box.briefing.distance)) }}
              </div>

              <div class="briefing-box__buttons">
                <button type="button" title="Kürzer" aria-label="Kürzer" :disabled="!box.canShorten" @click="changeDuration(box.briefing, -1)">
                  <i class="bi bi-dash-lg" aria-hidden="true"/>
                </button>
                <span>Dauer</span>
                <button type="button" title="Länger" aria-label="Länger" :disabled="!box.canLengthen" @click="changeDuration(box.briefing, 1)">
                  <i class="bi bi-plus-lg" aria-hidden="true"/>
                </button>
              </div>
              <div class="briefing-box__buttons">
                <button type="button" title="Weniger Abstand" aria-label="Weniger Abstand" :disabled="!box.canCloser" @click="changeGap(box.briefing, -1)">
                  <i class="bi bi-dash-lg" aria-hidden="true"/>
                </button>
                <span>Abstand</span>
                <button type="button" title="Mehr Abstand" aria-label="Mehr Abstand" :disabled="!box.canFarther" @click="changeGap(box.briefing, 1)">
                  <i class="bi bi-plus-lg" aria-hidden="true"/>
                </button>
              </div>
              <div v-if="box.briefing.can_flip" class="briefing-box__buttons">
                <button type="button" class="briefing-box__flip" @click="flip(box.briefing)">
                  <i class="bi bi-arrow-down-up" aria-hidden="true"/>
                  {{ box.after ? 'davor' : 'danach' }}
                </button>
              </div>
            </article>
          </div>
        </template>
      </div>
    </div>

    <footer class="briefing-dialog__footer">
      <button type="button" class="glass-btn-secondary briefing-dialog__action" @click="emit('close')">
        Abbrechen
      </button>
      <button type="button" class="glass-btn-accent briefing-dialog__action" :disabled="isGenerating" @click="save">
        Speichern und neu generieren
      </button>
    </footer>
  </div>
</template>

<style scoped>
.briefing-dialog {
  display: flex;
  flex-direction: column;
  height: 100%;
  min-height: 0;
  gap: 0.75rem;
}

.briefing-dialog__bar,
.briefing-dialog__footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
}

.briefing-dialog__footer {
  justify-content: flex-end;
}

.briefing-dialog__action {
  padding: 0.7rem 1.4rem;
  font-size: 1rem;
}

.briefing-dialog__scroll {
  flex: 1 1 auto;
  min-height: 0;
  overflow: auto;
}

.briefing-grid {
  display: grid;
  grid-template-columns: repeat(var(--columns), minmax(7.5rem, 1fr));
  column-gap: 0.4rem;
}

.briefing-column {
  display: flex;
  flex-direction: column;
}

.briefing-column--before {
  justify-content: flex-end;
}

.briefing-opening {
  grid-column: 1 / -1;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: 0.25rem 1rem;
  border: 1px solid var(--color-accent);
  border-radius: var(--radius);
  background: var(--color-accent-soft);
  color: var(--color-text);
}

.briefing-box {
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
  padding: 0.35rem 0.4rem;
  border: 1px solid var(--color-border);
  border-top-width: 3px;
  border-radius: var(--radius);
  background: var(--color-bg-muted);
  color: var(--color-text);
  font-size: 0.75rem;
  text-align: center;
}

.briefing-box--changed {
  border-color: color-mix(in srgb, #b45309 45%, var(--color-border));
  background: color-mix(in srgb, #b45309 10%, transparent);
}

.briefing-box__title {
  font-weight: 700;
}

.briefing-box__standard {
  color: #b45309;
  font-style: italic;
}

.briefing-box__buttons {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 0.3rem;
}

.briefing-box__buttons button {
  min-width: 1.6rem;
  padding: 0.1rem 0.35rem;
  border: 1px solid var(--color-border);
  border-radius: var(--radius);
  background: var(--color-bg);
  cursor: pointer;
}

.briefing-box__buttons button:disabled {
  opacity: 0.35;
  cursor: default;
}
</style>
