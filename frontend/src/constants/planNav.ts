/**
 * Names, icons and paths of the planner pages. The main menu and every cross-reference
 * (ScreenLink) read them from here, so a renamed page changes everywhere at once.
 */
import {ADMIN_SECTIONS} from '@/constants/adminNav'

/** Pages that only exist for some events or people. */
export type PlanNavCondition = 'integration' | 'afternoon' | 'protected'

export type PlanNavChild = {
  name: string
  path: string
  icon: string
  condition?: PlanNavCondition
}

export type PlanNavEntry = {
  name: string
  path: string
  icon: string
  children?: PlanNavChild[]
}

/** One page for all programs; the real path ends with the program, e.g. /plan/teams/challenge. */
export const TEAMS_ORDER_PATH = '/plan/teams/:program'

export const PLAN_NAV: PlanNavEntry[] = [
  {name: 'Übersicht', path: '/plan/overview', icon: 'bi-house-door'},
  {
    name: 'Ablauf',
    path: '/plan/schedule',
    icon: 'bi-list-check',
    children: [
      {name: 'Allgemein', path: '/plan/schedule', icon: 'bi-sliders2-vertical'},
      {name: 'Integration', path: '/plan/schedule/integration', icon: 'bi-puzzle', condition: 'integration'},
      {name: 'Zeiten', path: '/plan/schedule/times', icon: 'bi-clock'},
      {name: 'Briefings', path: '/plan/schedule/briefings', icon: 'bi-megaphone'},
      {name: 'Nachmittag', path: '/plan/schedule/afternoon', icon: 'bi-sunset', condition: 'afternoon'},
      {name: 'Expertenparameter', path: '/plan/schedule/expert', icon: 'bi-gear-wide-connected'},
      {name: 'Geschützte Parameter', path: '/plan/schedule/protected', icon: 'bi-shield-lock', condition: 'protected'},
    ],
  },
  {
    name: 'Zusätzliche Aktivitäten',
    path: '/plan/schedule/free',
    icon: 'bi-calendar-plus',
    children: [
      {name: 'Freie Blöcke', path: '/plan/schedule/free', icon: 'bi-calendar2-plus'},
      {name: 'Slot-Blöcke', path: '/plan/schedule/slots', icon: 'bi-grid-3x3-gap'},
    ],
  },
  {
    name: 'Teams',
    path: '/plan/teams/data',
    icon: 'bi-people',
    children: [
      {name: 'Teamdaten', path: '/plan/teams/data', icon: 'bi-table'},
      {name: 'Reihenfolge', path: TEAMS_ORDER_PATH, icon: 'bi-sort-numeric-down'},
    ],
  },
  {
    name: 'Vor Ort',
    path: '/plan/rooms',
    icon: 'bi-building',
    children: [
      {name: 'Räume', path: '/plan/rooms', icon: 'bi-door-open'},
      {name: 'WLAN', path: '/plan/publish/wlan', icon: 'bi-wifi'},
    ],
  },
  {
    name: 'Helfer:innen',
    path: '/plan/volunteers',
    icon: 'bi-person-heart',
    children: [
      {name: 'Personen', path: '/plan/volunteers', icon: 'bi-person-lines-fill'},
      {name: 'Helfer:innenliste', path: '/plan/volunteers/roster', icon: 'bi-clipboard-check'},
      {name: 'Zuordnung', path: '/plan/volunteers/staffing', icon: 'bi-diagram-3'},
    ],
  },
  {
    name: 'Ausgabe',
    path: '/plan/publish',
    icon: 'bi-broadcast',
    children: [
      {name: 'Logos', path: '/plan/publish/logos', icon: 'bi-hexagon-half'},
      {name: 'Öffentliche Seite', path: '/plan/publish', icon: 'bi-link-45deg'},
      {name: 'Slideshow', path: '/plan/publish/digital', icon: 'bi-display'},
      {name: 'PowerPoint', path: '/plan/publish/powerpoint', icon: 'bi-file-earmark-slides'},
      {name: 'Drucksachen', path: '/plan/publish/analog', icon: 'bi-printer'},
      {name: 'Namensschilder', path: '/plan/publish/namensschilder', icon: 'bi-person-badge'},
      {name: 'Bestellungen', path: '/plan/publish/orders', icon: 'bi-cart'},
    ],
  },
  {
    name: 'am Tag',
    path: '/plan/live/cockpit',
    icon: 'bi-play-circle',
    children: [
      {name: 'Cockpit', path: '/plan/live/cockpit', icon: 'bi-speedometer2'},
      {name: 'Cockpit App', path: '/plan/live/cockpit-app', icon: 'bi-phone'},
      {name: 'Check-In App', path: '/plan/live/check-in', icon: 'bi-person-check'},
    ],
  },
]

/** Pages outside the main menu that others refer to. */
const OTHER_SCREENS: PlanNavEntry[] = [
  {
    name: 'Hilfe',
    path: '/plan/help',
    icon: 'bi-question-circle',
    children: [
      {name: 'So funktioniert der Generator', path: '/plan/help/generator', icon: 'bi-diagram-3'},
    ],
  },
  {name: 'Zugangsverwaltung', path: '/plan/access', icon: 'bi-person-lock'},
]

export type PlanScreen = {
  /** Page name alone, e.g. „WLAN“. */
  name: string
  /** Menu path, e.g. „Vor Ort → WLAN“. */
  label: string
  icon: string
  condition?: PlanNavCondition
}

export function planScreen(rawPath: string): PlanScreen | null {
  const path = rawPath.replace(/[?#].*$/, '').replace(/\/$/, '')
  const entries = [...PLAN_NAV, ...OTHER_SCREENS]
  const inMenu = (wanted: string): PlanScreen | null => {
    for (const entry of entries) {
      const child = entry.children?.find((row) => row.path === wanted)
      if (child) {
        return {name: child.name, label: `${entry.name} → ${child.name}`, icon: child.icon, condition: child.condition}
      }
      if (entry.path === wanted) return {name: entry.name, label: entry.name, icon: entry.icon}
    }
    return null
  }

  const found = inMenu(path)
  if (found) return found
  if (/^\/plan\/teams\/[^/]+$/.test(path)) return inMenu(TEAMS_ORDER_PATH)

  const section = ADMIN_SECTIONS.find((row) => row.path === path)
  return section ? {name: section.label, label: `Admin → ${section.label}`, icon: section.icon} : null
}
