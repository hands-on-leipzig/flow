<script setup lang="ts">
/** A small drawing of a template, just enough to recognise it. Light in both modes, like the slides. */
defineProps<{type: string}>()

const FULL = ['FabricSlideContent', 'UrlSlideContent', 'WelcomeSlideContent']
/** The dark modules of a QR code, 7 × 7. */
const QR = ['1110111', '1010101', '1110111', '0001010', '1110110', '1011001', '1110101']
  .flatMap((row, y) => [...row].flatMap((cell, x) => cell === '1' ? [{x, y}] : []))
const LOGOS = [[14, 26], [62, 26], [110, 26], [38, 52], [86, 52]]
const PINS = [[52, 40], [76, 56], [96, 36], [110, 60]]
</script>

<template>
  <svg viewBox="0 0 160 90" class="sketch" aria-hidden="true">
    <rect width="160" height="90" fill="#e8edf3"/>
    <template v-if="!FULL.includes(type)">
      <rect x="10" y="8" width="62" height="7" rx="2" fill="#334155"/>
      <rect x="136" y="7" width="14" height="9" rx="2" fill="#94a3b8"/>
    </template>

    <template v-if="type === 'WelcomeSlideContent'">
      <rect x="18" y="20" width="124" height="46" rx="4" fill="#fff"/>
      <rect x="34" y="30" width="92" height="11" rx="3" fill="#334155"/>
      <rect x="52" y="48" width="56" height="5" rx="2" fill="#94a3b8"/>
    </template>

    <template v-else-if="type === 'HostSlideContent'">
      <rect x="10" y="22" width="140" height="52" rx="4" fill="#fff"/>
      <rect x="18" y="30" width="44" height="36" rx="3" fill="#cbd5e1"/>
      <path d="M26 50 40 37l14 13v11H26z" fill="#f78b1f"/>
      <rect x="72" y="32" width="58" height="7" rx="2" fill="#334155"/>
      <path d="M72 47h66M72 55h66M72 63h40" stroke="#94a3b8" stroke-width="3"/>
    </template>

    <template v-else-if="type === 'PartnersSlideContent'">
      <template v-for="([x, y], index) in LOGOS" :key="index">
        <rect :x="x" :y="y" width="38" height="20" rx="3" fill="#fff"/>
        <circle :cx="x + 11" :cy="y + 10" r="5" :fill="index % 2 ? '#64748b' : '#f78b1f'"/>
        <rect :x="x + 20" :y="y + 8" width="12" height="4" rx="1" fill="#94a3b8"/>
      </template>
    </template>

    <template v-else-if="type === 'AboutHotSlideContent'">
      <rect x="10" y="22" width="140" height="52" rx="4" fill="#fff"/>
      <rect v-for="x in [18, 62, 106]" :key="x" :x="x" y="29" width="36" height="18" rx="3" fill="#fde3c8"/>
      <rect v-for="x in [26, 70, 114]" :key="x" :x="x" y="35" width="20" height="6" rx="2" fill="#f78b1f"/>
      <path d="M18 56h84M18 65h62" stroke="#94a3b8" stroke-width="3"/>
      <rect x="120" y="53" width="16" height="16" fill="#334155"/>
    </template>

    <template v-else-if="type === 'SeasonSlideContent'">
      <rect x="10" y="22" width="140" height="52" rx="4" fill="#fff"/>
      <path d="m42 29 5 12 13 1-10 8 3 13-11-7-11 7 3-13-10-8 13-1z" fill="#f78b1f"/>
      <path d="M76 34h64M76 43h64M76 52h64M76 61h40" stroke="#94a3b8" stroke-width="3"/>
    </template>

    <template v-else-if="type === 'TeamNumbersSlideContent'">
      <rect v-for="x in [10, 59, 108]" :key="x" :x="x" y="24" width="42" height="48" rx="4" fill="#fff"/>
      <g fill="#f78b1f" font-size="20" font-weight="700" text-anchor="middle">
        <text x="31" y="50">12</text>
        <text x="80" y="50">24</text>
        <text x="129" y="50">8</text>
      </g>
      <rect v-for="x in [19, 68, 117]" :key="x" :x="x" y="59" width="24" height="4" rx="2" fill="#94a3b8"/>
    </template>

    <template v-else-if="type === 'PublicPlanUpcomingSlideContent'">
      <g v-for="(y, index) in [22, 40, 58]" :key="y">
        <rect x="10" :y="y" width="140" height="15" rx="3" fill="#fff"/>
        <rect x="10" :y="y" width="4" height="15" :fill="index ? '#94a3b8' : '#f78b1f'"/>
        <rect x="20" :y="y + 5" width="20" height="5" rx="2" fill="#334155"/>
        <rect x="48" :y="y + 5" :width="[70, 54, 62][index]" height="5" rx="2" fill="#94a3b8"/>
      </g>
    </template>

    <template v-else-if="type === 'PublicPlanNextEventSlideContent'">
      <rect x="10" y="22" width="140" height="52" rx="4" fill="#fff"/>
      <text x="80" y="47" font-size="20" font-weight="700" text-anchor="middle" fill="#f78b1f">10:30</text>
      <rect x="34" y="56" width="92" height="9" rx="3" fill="#334155"/>
    </template>

    <template v-else-if="type === 'QrPlanSlideContent'">
      <rect x="53" y="20" width="54" height="54" rx="4" fill="#fff"/>
      <rect v-for="({x, y}) in QR" :key="`${x}-${y}`" :x="59 + x * 6" :y="26 + y * 6" width="6" height="6" fill="#334155"/>
    </template>

    <template v-else-if="type === 'QrWifiSlideContent'">
      <template v-for="left in [22, 88]" :key="left">
        <rect :x="left" y="20" width="50" height="54" rx="4" fill="#fff"/>
        <rect v-for="({x, y}) in QR" :key="`${x}-${y}`" :x="left + 11 + x * 4" :y="40 + y * 4" width="4" height="4" fill="#334155"/>
      </template>
      <path d="M38 30q9-7 18 0M42 34q5-4 10 0" fill="none" stroke="#f78b1f" stroke-width="2.5" stroke-linecap="round"/>
      <circle cx="113" cy="30" r="5.5" fill="none" stroke="#f78b1f" stroke-width="2.5"/>
      <path d="M113 27v3.5h3" fill="none" stroke="#f78b1f" stroke-width="2"/>
    </template>

    <template v-else-if="type === 'TeamsMapSlideContent'">
      <rect x="10" y="22" width="140" height="52" rx="4" fill="#cfe5d3"/>
      <path d="M10 62q34-20 58-6t82-20v34a4 4 0 0 1-4 4H14a4 4 0 0 1-4-4z" fill="#b6d4e8"/>
      <path v-for="([x, y]) in PINS" :key="x" :d="`M${x} ${y}c-9-11-5-17 0-17s9 6 0 17z`" fill="#f78b1f"/>
    </template>

    <template v-else-if="type === 'TeamsTableSlideContent'">
      <template v-for="(x, column) in [10, 83]" :key="x">
        <rect :x="x" y="22" width="67" height="52" rx="4" fill="#fff"/>
        <rect :x="x" y="22" width="67" height="10" rx="4" :fill="column ? '#94a3b8' : '#f78b1f'"/>
        <template v-for="y in [38, 47, 56, 65]" :key="y">
          <rect :x="x + 6" :y="y" width="10" height="4" rx="1" fill="#334155"/>
          <rect :x="x + 21" :y="y" width="38" height="4" rx="1" fill="#cbd5e1"/>
        </template>
      </template>
    </template>

    <template v-else-if="type === 'FutureGameSlideContent' || type === 'RobotGameSlideContent'">
      <rect x="10" y="22" width="140" height="52" rx="4" fill="#fff"/>
      <g v-for="(y, index) in [27, 39, 51, 63]" :key="y">
        <circle cx="21" :cy="y + 4" r="4" :fill="index ? '#cbd5e1' : '#f78b1f'"/>
        <rect x="32" :y="y + 1" :width="[46, 38, 50, 34][index]" height="5" rx="2" fill="#334155"/>
        <template v-if="type === 'RobotGameSlideContent'">
          <rect v-for="x in [92, 108, 124]" :key="x" :x="x" :y="y + 1" width="10" height="5" rx="1" fill="#cbd5e1"/>
        </template>
        <rect v-else x="92" :y="y" :width="[50, 42, 32, 24][index]" height="7" rx="2" :fill="index ? '#cbd5e1' : '#f78b1f'"/>
      </g>
    </template>

    <template v-else-if="type === 'SurveyTeamsSlideContent' || type === 'SurveyCoachesSlideContent'">
      <rect x="10" y="22" width="140" height="52" rx="4" fill="#fff"/>
      <g v-if="type === 'SurveyTeamsSlideContent'" fill="none" stroke="#f78b1f" stroke-width="2.5" stroke-linecap="round">
        <circle cx="38" cy="46" r="14"/>
        <path d="M32 42v1M44 42v1M31 50q7 7 14 0"/>
      </g>
      <g v-else stroke="#94a3b8" stroke-width="3">
        <path v-for="y in [34, 46, 58]" :key="y" :d="`M36 ${y + 2}h34`"/>
        <path v-for="y in [34, 46, 58]" :key="`c${y}`" :d="`m20 ${y + 1} 3 4 6-7`" fill="none" stroke="#f78b1f"/>
      </g>
      <rect v-for="({x, y}) in QR" :key="`${x}-${y}`" :x="96 + x * 6" :y="27 + y * 6" width="6" height="6" fill="#334155"/>
    </template>

    <template v-else-if="type === 'PhotosSlideContent'">
      <rect x="26" y="22" width="108" height="54" rx="4" fill="#fff"/>
      <rect x="31" y="27" width="98" height="44" rx="2" fill="#b6d4e8"/>
      <circle cx="113" cy="38" r="5.5" fill="#f78b1f"/>
      <path d="m31 71 27-27 19 17 12-9 40 19z" fill="#64748b"/>
    </template>

    <template v-else-if="type === 'FabricSlideContent'">
      <rect x="14" y="14" width="132" height="62" rx="4" fill="none" stroke="#94a3b8" stroke-width="2" stroke-dasharray="5 4"/>
      <text x="30" y="58" font-size="34" font-weight="700" fill="#334155">T</text>
      <rect x="66" y="34" width="24" height="24" rx="3" fill="#f78b1f"/>
      <circle cx="116" cy="46" r="13" fill="#94a3b8"/>
    </template>

    <template v-else-if="type === 'UrlSlideContent'">
      <rect x="8" y="8" width="144" height="74" rx="4" fill="#fff"/>
      <path d="M8 22V12a4 4 0 0 1 4-4h136a4 4 0 0 1 4 4v10z" fill="#94a3b8"/>
      <circle v-for="x in [16, 23, 30]" :key="x" :cx="x" cy="15" r="2.3" fill="#fff"/>
      <rect x="40" y="11.5" width="100" height="7" rx="3.5" fill="#fff"/>
      <rect x="16" y="30" width="128" height="18" rx="2" fill="#fde3c8"/>
      <path d="M16 57h60M16 66h60M16 75h36" stroke="#cbd5e1" stroke-width="3"/>
      <rect x="92" y="54" width="52" height="22" rx="2" fill="#cbd5e1"/>
    </template>
  </svg>
</template>

<style scoped>
.sketch {
  display: block;
  width: 100%;
  border-radius: 6px;
}
</style>
