<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { formatTimeOnly } from '@/utils/dateTimeFormat';
import { programLogoAlt, programLogoSrc } from '@/utils/images';
import type { EventProgramRef } from '@/utils/eventPrograms';
import { defaultTableFieldLabel } from '@/utils/tableFieldLabels';

const props = withDefaults(defineProps<{
  result: any;
  programs?: EventProgramRef[];
  showDemoData?: boolean;
  /** Everything shown is running right now. */
  current?: boolean;
}>(), {
  programs: () => [],
  showDemoData: false,
  current: false,
});

function programByName(name: string): EventProgramRef | undefined {
  const wanted = name.toUpperCase();
  return props.programs.find((program) => String(program.name || '').toUpperCase() === wanted);
}

function isJointGroup(meta: { first_program_id?: number | string | null } | null | undefined): boolean {
  const id = meta?.first_program_id;
  return id == null || Number(id) === 0;
}

function groupLogoRef(meta: {
  logo_stem?: string | null;
  first_program_name?: string | null;
  display_name?: string | null;
  official_name?: string | null;
  first_program_id?: number | string | null;
} | null | undefined) {
  return {
    logo_stem: meta?.logo_stem ?? null,
    name: meta?.first_program_name ?? null,
    display_name: meta?.display_name ?? null,
    official_name: meta?.official_name ?? null,
    first_program: meta?.first_program_id == null ? 0 : Number(meta.first_program_id),
  };
}

/** Colour of the program; what is for everyone gets a neutral one. */
function groupColor(meta: { first_program_id?: number | string | null; first_program_name?: string | null } | null | undefined): string {
  const hex = isJointGroup(meta) ? null : programByName(String(meta?.first_program_name ?? ''))?.color_hex;
  return hex ? `#${String(hex).replace(/^#/, '')}` : '#475569';
}

const containerRef = ref<HTMLElement | null>(null);
const contentRef = ref<HTMLElement | null>(null);

/** The cards stand in as many columns as let them be shown largest. */
const CARD_WIDTH = 400;
const CARD_GAP = 20;
const MAX_COLUMNS = 5;
const layout = ref({ columns: 1, scale: 1 });
let resizeObserver: ResizeObserver | null = null;

function arrange() {
  const container = containerRef.value;
  const content = contentRef.value;
  if (!container?.clientHeight || !content) return;
  let best = { columns: 1, scale: 0 };
  for (let columns = 1; columns <= Math.min(MAX_COLUMNS, groups.value.length); columns++) {
    const width = columns * CARD_WIDTH + (columns - 1) * CARD_GAP;
    content.style.width = `${width}px`;
    content.style.columnCount = String(columns);
    const scale = Math.min(container.clientWidth / width, container.clientHeight / content.scrollHeight);
    if (scale > best.scale) best = { columns, scale };
  }
  // A single card does not fill the whole slide.
  best.scale = Math.min(best.scale, container.clientHeight / 340);
  content.style.width = `${best.columns * CARD_WIDTH + (best.columns - 1) * CARD_GAP}px`;
  content.style.columnCount = String(best.columns);
  layout.value = best;
}

onMounted(() => {
  // Also fires when a hidden slide is shown.
  resizeObserver = new ResizeObserver(arrange);
  resizeObserver.observe(containerRef.value!);
  document.fonts.ready.then(arrange);
});
onUnmounted(() => resizeObserver?.disconnect());

// This should be used in the future as a scaling preview, currently unused.
function getDemoData() {
  return {
    "plan_id": 19,
    "groups": [
      {
        "activity_group_id": 1203,
        "group_meta": {
          "name": "Er\u00f6ffnung Challenge",
          "first_program_id": 3,
          "first_program_name": "CHALLENGE",
          "description": "Der Challenge Wettbewerb wird er\u00f6ffnet"
        },
        "activities": {
          "4381": {
            "activity_id": 4381,
            "start_time": "2026-01-24 09:00:00",
            "end_time": "2026-01-24 09:30:00",
            "activity_name": "Er\u00f6ffnung C",
            "meta": {
              "name": "Er\u00f6ffnung Challenge",
              "first_program_id": 3,
              "first_program_name": "CHALLENGE",
              "description": "Der Challenge Wettbewerb wird er\u00f6ffnet"
            },
            "program": "CHALLENGE",
            "lane": null,
            "team": null,
            "table_1": null,
            "table_1_name": null,
            "table_1_team": null,
            "table_2": null,
            "table_2_name": null,
            "table_2_team": null,
            "team_name": null,
            "table_1_team_name": null,
            "table_2_team_name": null,
            "room": {
              "room_type_id": 45,
              "room_type_name": "Er\u00f6ffnung Challenge",
              "room_id": null,
              "room_name": "Großer Saal"
            }
          }
        }
      },
      {
        "activity_group_id": 1215,
        "group_meta": {
          "name": "Robot-Game Vorrunde 1",
          "first_program_id": 3,
          "first_program_name": "CHALLENGE",
          "description": "Die erste von drei Robot-Game Runden"
        },
        "activities": {
          "4466": {
            "activity_id": 4466,
            "start_time": "2026-01-24 09:45:00",
            "end_time": "2026-01-24 09:50:00",
            "activity_name": "Match",
            "meta": {
              "name": "Robot-Game Match",
              "first_program_id": 3,
              "first_program_name": "CHALLENGE",
              "description": "In einem Match stehen sich zwei Teams gegen\u00fcber. Ein Match dauert 2:30 Min. Danach vergeben die Schiedsrichter:innen Punkte pro gel\u00f6ster Aufgabe"
            },
            "program": "CHALLENGE",
            "lane": null,
            "team": null,
            "table_1": 3,
            "table_1_name": "Tisch 1",
            "table_1_team": 9,
            "table_2": 4,
            "table_2_name": "Tisch 2",
            "table_2_team": 11,
            "team_name": null,
            "table_1_team_name": "JFG B\u00e4ren",
            "table_2_team_name": "WHG - Robotics",
            "room": {"room_type_id": 1, "room_type_name": "Robot-Game-Bereich", "room_id": null, "room_name": "Großer Saal"}
          },
          "4467": {
            "activity_id": 4467,
            "start_time": "2026-01-24 09:50:00",
            "end_time": "2026-01-24 09:55:00",
            "activity_name": "Match",
            "meta": {
              "name": "Robot-Game Match",
              "first_program_id": 3,
              "first_program_name": "CHALLENGE",
              "description": "In einem Match stehen sich zwei Teams gegen\u00fcber. Ein Match dauert 2:30 Min. Danach vergeben die Schiedsrichter:innen Punkte pro gel\u00f6ster Aufgabe"
            },
            "program": "CHALLENGE",
            "lane": null,
            "team": null,
            "table_1": 1,
            "table_1_name": "Tisch 3",
            "table_1_team": 10,
            "table_2": 2,
            "table_2_name": "Tisch 4",
            "table_2_team": 13,
            "team_name": null,
            "table_1_team_name": "Unbrickables",
            "table_2_team_name": "AFR",
            "room": {"room_type_id": 1, "room_type_name": "Robot-Game-Bereich", "room_id": null, "room_name": "Großer Saal"}
          }
        }
      }, {
        "activity_group_id": 1216,
        "group_meta": {
          "name": "Jurybewertung",
          "first_program_id": 3,
          "first_program_name": "CHALLENGE",
          "description": "Die Teams pr\u00e4sentieren ihre Forschung und ihr Roboterdesign. Anschlie\u00dfend f\u00fcllen die Juror:innen Bewertungsb\u00f6gen aus"
        },
        "activities": {
          "4473": {
            "activity_id": 4473,
            "start_time": "2026-01-24 09:50:00",
            "end_time": "2026-01-24 10:30:00",
            "activity_name": "Mit Team",
            "meta": {
              "name": "Jurygespr\u00e4ch",
              "first_program_id": 3,
              "first_program_name": "CHALLENGE",
              "description": "Die Teams pr\u00e4sentieren ihre Forschung und ihr Roboterdesign. Zu beiden stellen die Juror:innen Fragen"
            },
            "program": "CHALLENGE",
            "lane": 1,
            "team": 21,
            "table_1": null,
            "table_1_name": null,
            "table_1_team": null,
            "table_2": null,
            "table_2_name": null,
            "table_2_team": null,
            "team_name": "RoHoKi",
            "table_1_team_name": null,
            "table_2_team_name": null,
            "room": {"room_type_id": 2, "room_type_name": "Jury 1", "room_id": null, "room_name": "Garching"}
          },
          "4474": {
            "activity_id": 4474,
            "start_time": "2026-01-24 09:50:00",
            "end_time": "2026-01-24 10:30:00",
            "activity_name": "Mit Team",
            "meta": {
              "name": "Jurygespr\u00e4ch",
              "first_program_id": 3,
              "first_program_name": "CHALLENGE",
              "description": "Die Teams pr\u00e4sentieren ihre Forschung und ihr Roboterdesign. Zu beiden stellen die Juror:innen Fragen"
            },
            "program": "CHALLENGE",
            "lane": 2,
            "team": 22,
            "table_1": null,
            "table_1_name": null,
            "table_1_team": null,
            "table_2": null,
            "table_2_name": null,
            "table_2_team": null,
            "team_name": "RoboRo",
            "table_1_team_name": null,
            "table_2_team_name": null,
            "room": {"room_type_id": 3, "room_type_name": "Jury 2", "room_id": null, "room_name": "B.123"}
          },
          "4475": {
            "activity_id": 4475,
            "start_time": "2026-01-24 09:50:00",
            "end_time": "2026-01-24 10:30:00",
            "activity_name": "Mit Team",
            "meta": {
              "name": "Jurygespr\u00e4ch",
              "first_program_id": 3,
              "first_program_name": "CHALLENGE",
              "description": "Die Teams pr\u00e4sentieren ihre Forschung und ihr Roboterdesign. Zu beiden stellen die Juror:innen Fragen"
            },
            "program": "CHALLENGE",
            "lane": 3,
            "team": 23,
            "table_1": null,
            "table_1_name": null,
            "table_1_team": null,
            "table_2": null,
            "table_2_name": null,
            "table_2_team": null,
            "team_name": "PaRaMeRoS",
            "table_1_team_name": null,
            "table_2_team_name": null,
            "room": {"room_type_id": 4, "room_type_name": "Jury 3", "room_id": null, "room_name": "A.101"}
          },
          "4476": {
            "activity_id": 4476,
            "start_time": "2026-01-24 09:50:00",
            "end_time": "2026-01-24 10:30:00",
            "activity_name": "Mit Team",
            "meta": {
              "name": "Jurygespr\u00e4ch",
              "first_program_id": 3,
              "first_program_name": "CHALLENGE",
              "description": "Die Teams pr\u00e4sentieren ihre Forschung und ihr Roboterdesign. Zu beiden stellen die Juror:innen Fragen"
            },
            "program": "CHALLENGE",
            "lane": 4,
            "team": 24,
            "table_1": null,
            "table_1_name": null,
            "table_1_team": null,
            "table_2": null,
            "table_2_name": null,
            "table_2_team": null,
            "team_name": "SOMZ Robotics",
            "table_1_team_name": null,
            "table_2_team_name": null,
            "room": {"room_type_id": 5, "room_type_name": "Jury 4", "room_id": null, "room_name": "Z.102"}
          }
        }
      }
    ]
  };
}

// Normalize to iterable array
function toArray(list: any): any[] {
  if (!list) return [];
  if (Array.isArray(list)) return list;
  return Object.values(list);
}

/** Groups from API with activities normalized to array. */
const groups = computed(() => {
  const result = props.showDemoData ? getDemoData() : props.result;
  const list = result.groups || [];
  return list.map((g: any) => ({
    ...g,
    activities: toArray(g.activities),
  }));
});

function roomLabel(a: any): string {
  const r = a?.room;
  if (r?.room_name) return r.room_name;
  if (a?.room_name) return a.room_name;
  if (r?.room_type_name) return r.room_type_name;
  return '';
}

function teamLabel(name?: string | null): string {
  const nm = (name ?? '').trim();
  if (nm) return nm;
  return '-';
}

function tableName(a: any, side: 1 | 2): string {
  const name = side === 1 ? a?.table_1_name : a?.table_2_name;
  const num = side === 1 ? a?.table_1 : a?.table_2;
  const fp = Number(a?.first_program_id ?? a?.activity_first_program_id ?? 3);
  const count = (Number(a?.table_1) === 3 || Number(a?.table_1) === 4
    || Number(a?.table_2) === 3 || Number(a?.table_2) === 4) ? 4 : 0;
  return name ?? (num != null ? defaultTableFieldLabel(fp, Number(num), count) : '');
}

function hasTables(a: any): boolean {
  return a?.table_1 != null || a?.table_2 != null;
}

function hasSingleTeam(a: any): boolean {
  return a?.team != null || (a?.team_name?.trim());
}

function description(a: any, group: any): string {
  return a?.meta?.description ?? group?.group_meta?.description ?? '';
}

watch(
  () => props.result,
  () => nextTick(arrange),
  { deep: true }
);
</script>

<template>
  <div ref="containerRef" class="plan-audience-container">
    <div
        v-if="groups.length"
        ref="contentRef"
        class="plan-audience-content"
        :style="{ transform: `scale(${layout.scale})` }"
    >
      <div
          v-for="g in groups"
          :key="g.activity_group_id"
          class="audience-group"
          :class="{ 'audience-group--current': props.current }"
          :style="{ '--program-color': groupColor(g.group_meta) }"
      >
        <div class="audience-group-header">
          <template v-if="isJointGroup(g.group_meta)">
            <img
                v-if="programByName('EXPLORE')"
                :src="programLogoSrc(programByName('EXPLORE'))"
                :alt="programLogoAlt(programByName('EXPLORE'))"
                class="audience-program-icon"
            />
            <img
                v-if="programByName('CHALLENGE')"
                :src="programLogoSrc(programByName('CHALLENGE'))"
                :alt="programLogoAlt(programByName('CHALLENGE'))"
                class="audience-program-icon"
            />
          </template>
          <img
              v-else
              :src="programLogoSrc(groupLogoRef(g.group_meta))"
              :alt="programLogoAlt(groupLogoRef(g.group_meta))"
              class="audience-program-icon"
          />
          <span class="audience-group-title">
            {{ g.group_meta?.name ?? '' }}
          </span>
        </div>

        <div class="audience-activity-list">
          <div
              v-for="a in g.activities"
              :key="a.activity_id"
              class="audience-activity-item"
          >
            <div class="audience-row-main">
              <span class="audience-time">
                {{ formatTimeOnly(a.start_time, true) }}<template
                  v-if="g.activities.length === 1 && !hasTables(a)">–{{ formatTimeOnly(a.end_time, true) }}</template>
              </span>
              <span v-if="roomLabel(a)" class="audience-room"><i class="bi bi-geo" aria-hidden="true"/> {{ roomLabel(a) }}</span>
            </div>
            <!-- RG: Tische mit Teams -->
            <div v-if="hasTables(a)" class="audience-tables-block">
              <table class="audience-tables-align">
                <tbody>
                <tr>
                  <td>{{ tableName(a, 1) }}</td>
                  <td class="text-right">{{ tableName(a, 2) }}</td>
                </tr>
                <tr>
                  <td>{{ teamLabel(a.table_1_team_name) }}</td>
                  <td class="text-right">{{ teamLabel(a.table_2_team_name) }}</td>
                </tr>
                </tbody>
              </table>
            </div>
            <!-- Einzelne Teams z.B bei Jury -->
            <div v-else-if="hasSingleTeam(a)" class="audience-row-extra">
              <span class="audience-team">{{ teamLabel(a?.team_name) }}</span>
            </div>
            <!-- Beschreibung nur bei Einzelaktivitäten, z.B. Eröffnung oder freie Blöcke -->
            <p v-if="g.activities.length === 1 && description(a, g) && !hasTables(a)" class="audience-description">
              {{ description(a, g) }}
            </p>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.plan-audience-container {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  height: 100%;
  overflow: hidden;
}

.plan-audience-content {
  flex-shrink: 0;
  column-gap: 20px;
}

/* Like the entries of the online schedule: light card, stripe in the colour of the program. */
.audience-group {
  display: inline-block;
  width: 100%;
  margin: 5px 0;
  break-inside: avoid;
  border: 1px solid #e2e8f0;
  border-left: 6px solid var(--program-color);
  border-radius: 9px;
  background: rgba(255, 255, 255, 0.95);
  box-shadow: 0 2px 8px rgba(15, 23, 42, 0.12);
  overflow: hidden;
  color: #111827;
}

.audience-group-header {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px 14px;
  background: #f8fafc;
  border-bottom: 1px solid #e2e8f0;
}

.audience-group--current .audience-group-header {
  background: #ffedd5;
  border-bottom-color: #fdba74;
}

.audience-program-icon {
  width: 30px;
  height: 30px;
  flex-shrink: 0;
  object-fit: contain;
}

.audience-group-title {
  font-size: 22px;
  font-weight: 700;
  line-height: 1.2;
}

.audience-activity-item {
  padding: 7px 14px 8px;
  font-size: 18px;
  line-height: 1.35;
  border-bottom: 1px solid #e2e8f0;
}

.audience-activity-item:last-child {
  border-bottom: none;
}

.audience-row-main {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 12px;
}

.audience-time {
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.audience-group--current .audience-time {
  color: #9a3412;
}

.audience-room {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: 16px;
  color: #6b7280;
}

.audience-tables-align {
  width: 100%;
  table-layout: fixed;
  border-collapse: collapse;
}

.audience-tables-align td {
  padding: 0;
  vertical-align: top;
  font-weight: 700;
  overflow-wrap: anywhere;
}

.audience-tables-align tr:first-child td {
  font-size: 15px;
  font-weight: 400;
  color: #6b7280;
}

.audience-team {
  font-weight: 700;
  overflow-wrap: anywhere;
}

.audience-description {
  margin: 2px 0 0;
  font-size: 15px;
  line-height: 1.35;
  color: #4b5563;
}
</style>
