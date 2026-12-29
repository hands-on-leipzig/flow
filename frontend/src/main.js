import {createApp} from 'vue'
import App from './App.vue'
import {createRouter, createWebHistory} from 'vue-router'
import axios from 'axios'
import './assets/main.css'
import '@hands-on/glass/styles/content.css'
import './assets/glass-layout.css'
import './assets/volunteers.css'
import './assets/settings-split-layout.css'
import keycloak from "@/keycloak.js";
import Schedule from "@/components/Schedule.vue";
import ScheduleGeneral from "@/components/ScheduleGeneral.vue";
import ScheduleTimes from "@/components/ScheduleTimes.vue";
import ScheduleIntegration from "@/components/ScheduleIntegration.vue";
import ScheduleAfternoon from "@/components/ScheduleAfternoon.vue";
import ScheduleExpert from "@/components/ScheduleExpert.vue";
import ScheduleBriefings from "@/components/ScheduleBriefings.vue";
import ScheduleProtected from "@/components/ScheduleProtected.vue";
import ScheduleFreeActivities from "@/components/ScheduleFreeActivities.vue";
import Logos from "@/components/Logos.vue";
import {createPinia, setActivePinia} from "pinia";
import dayjs from "dayjs";
import 'dayjs/locale/de';
import Rooms from "@/components/Rooms.vue";
import HomeOverview from "@/components/HomeOverview.vue";
import HelpCatalog from "@/components/HelpCatalog.vue";
import HelpGenerator from "@/components/HelpGenerator.vue";
import PublishControl from "@/components/PublishControl.vue";
import PublishDistribution from "@/components/publish/PublishDistribution.vue";
import PublishWlan from "@/components/publish/PublishWlan.vue";
import PublishDigital from "@/components/publish/PublishDigital.vue";
import PublishAnalog from "@/components/publish/PublishAnalog.vue";
import PublishNameTags from "@/components/publish/PublishNameTags.vue";
import PublishOrders from "@/components/publish/PublishOrders.vue";
import PublishPowerPoint from "@/components/publish/PublishPowerPoint.vue";
import EventDayShell from "@/components/EventDayShell.vue";
import EventDayCheckIn from "@/components/EventDayCheckIn.vue";
import EventDayCockpit from "@/components/EventDayCockpit.vue";
import EventDayCockpitDesktop from "@/components/EventDayCockpitDesktop.vue";
import CheckInReception from "@/components/CheckInReception.vue";
import CockpitApp from "@/components/CockpitApp.vue";
import {ADMIN_DEFAULT_SECTION} from '@/constants/adminNav'
// Admin is lazy-loaded - only loads when /admin route is accessed
// This reduces initial bundle size since most users are not admins
import Teams from "@/components/Teams.vue";
import TeamsProgram from "@/components/teams/TeamsProgram.vue";
import TeamsTeamData from "@/components/teams/TeamsTeamData.vue";
import VolunteersPeople from "@/components/VolunteersPeople.vue";
import VolunteersRoster from "@/components/VolunteersRoster.vue";
import VolunteersStaffing from "@/components/VolunteersStaffing.vue";
import Preview from "@/components/molecules/Preview.vue";
import PlanPopout from "@/components/PlanPopout.vue";
import Carousel from "@/components/Carousel.vue";
import EditSlide from "@/components/EditSlide.vue";
import PlanLayout from "@/components/PlanLayout.vue";
import PublicEvent from "@/components/PublicEvent.vue";
import PublicSchedule from "@/components/PublicSchedule.vue";
import PublicSchedulePrint from "@/components/PublicSchedulePrint.vue";
import EventNotFound from "@/components/EventNotFound.vue";
import UnauthorizedAccess from "@/components/UnauthorizedAccess.vue";
import ScorApp from "@/components/scor/ScorApp.vue";
import ScorPractice from "@/components/scor/ScorPractice.vue";
import ScorPublished from "@/components/scor/ScorPublished.vue";
import PublicScores from "@/components/PublicScores.vue";
import Profile from "@/components/Profile.vue";
import AccessManagement from "@/components/AccessManagement.vue";
import {useEventStore} from "@/stores/event";
import {useProgramsStore} from "@/stores/programs";
import {useApps} from "@/composables/useApps";
import {firstTeamsPath} from "@/utils/eventPrograms";
import {flowUrl, isScoreHost, isScorePath, scorePath} from "@/utils/scoreHost";
import StandaloneSlide from "@/components/StandaloneSlide.vue";
import {registerSW} from 'virtual:pwa-register'
import '@hands-on/glass/styles.css'
import './assets/wise-shell.css'
import {initTheme} from '@hands-on/glass/theme'

initTheme()

const scoreRoutes = [
    {path: scorePath('/uebung/:eventId'), component: ScorPractice, props: true, meta: {public: true}},
    {path: scorePath('/ergebnisse/:eventId'), component: ScorPublished, props: true, meta: {public: true}},
    {path: scorePath(), component: ScorApp},
    {path: scorePath('/:eventId(\\d+)'), component: ScorApp},
    {path: scorePath('/:eventId(\\d+)/round/:round(\\d+)/team/:teamId'), component: ScorApp},
    // Sheets used to hang on the match id, which changes when the plan is regenerated.
    {path: scorePath('/:eventId(\\d+)/match/:matchId/team/:teamId'), redirect: (to) => scorePath(`/${to.params.eventId}`)},
    {path: scorePath('/:eventId(\\d+)/jury/:teamId'), component: ScorApp},
]

// Old links (/scor/…, QR codes, mails) and /score/… on the SCORE host.
function scorePrefixRedirects(prefix) {
    const strip = (to) => ({path: scorePath(to.path.slice(prefix.length)), query: to.query, hash: to.hash})
    return [
        {path: prefix, redirect: strip},
        {path: `${prefix}/:rest(.*)`, redirect: strip},
    ]
}

const unauthorizedRoute = {path: '/unauthorized', component: UnauthorizedAccess, meta: {public: true}}

const scoreHostRoutes = [
    ...scoreRoutes,
    ...scorePrefixRedirects('/score'),
    ...scorePrefixRedirects('/scor'),
    unauthorizedRoute,
    {
        path: '/:pathMatch(.*)*',
        component: {render: () => null},
        meta: {public: true},
        beforeEnter: (to) => {
            window.location.replace(flowUrl(to.fullPath))
            return false
        },
    },
]

const flowRoutes = [
    {path: '/carousel/:eventId', component: Carousel, props: true, meta: {public: true}},
    {path: '/carousel/:eventId/screen/:screen', component: Carousel, props: true, meta: {public: true}},
    {path: '/carousel/:eventId/:slideId', component: StandaloneSlide, props: true, meta: {public: true}},
    {path: '/scores/:eventId', component: PublicScores, props: true, meta: {public: true}},
    ...scoreRoutes,
    ...scorePrefixRedirects('/scor'),
    {
        path: '/public-schedule/:planId/print',
        component: PublicSchedulePrint,
        meta: {public: true, plain: true},
        props: (route) => ({planId: route.params.planId}),
    },
    {path: '/public-schedule/:planId', component: PublicSchedule, props: true, meta: {public: true}},
    // Slim second-screen plan view (auth required, no app chrome / event bootstrap)
    {path: '/plan/popout/:planId', component: PlanPopout, props: true, meta: {popout: true}},
    {
        path: '/plan',
        component: PlanLayout,
        redirect: '/plan/overview',
        children: [
            {path: 'overview', component: HomeOverview},
            {path: 'help', component: HelpCatalog},
            {path: 'help/generator', component: HelpGenerator},
            {path: 'event', redirect: '/plan/overview'},
            {
                path: 'schedule',
                component: Schedule,
                children: [
                    {path: '', name: 'schedule-general', component: ScheduleGeneral},
                    {path: 'integration', name: 'schedule-integration', component: ScheduleIntegration},
                    {path: 'times', name: 'schedule-times', component: ScheduleTimes},
                    {path: 'briefings', name: 'schedule-briefings', component: ScheduleBriefings},
                    {path: 'afternoon', name: 'schedule-afternoon', component: ScheduleAfternoon},
                    {path: 'expert', name: 'schedule-expert', component: ScheduleExpert},
                    {path: 'protected', name: 'schedule-protected', component: ScheduleProtected},
                    {path: 'blocks', redirect: {name: 'schedule-free'}},
                    {path: 'free', name: 'schedule-free', component: ScheduleFreeActivities},
                    {path: 'slots', name: 'schedule-slots', component: () => import('@/components/ScheduleSlotActivities.vue')},
                ],
            },
            {
                path: 'teams',
                component: Teams,
                redirect: () => firstTeamsPath(useEventStore().selectedEvent),
                children: [
                    {path: 'data', name: 'teams-data', component: TeamsTeamData},
                    {path: ':program', name: 'teams-program', component: TeamsProgram},
                ],
            },
            {path: 'volunteers', name: 'volunteers-people', component: VolunteersPeople},
            {path: 'volunteers/roster', name: 'volunteers-roster', component: VolunteersRoster},
            {path: 'volunteers/staffing', name: 'volunteers-staffing', component: VolunteersStaffing},
            {path: 'logos', redirect: '/plan/publish/logos'},
            {path: 'events', redirect: '/plan/overview'},
            {path: 'rooms', component: Rooms},
            {
                path: 'publish',
                component: PublishControl,
                children: [
                    {path: '', name: 'publish-distribution', component: PublishDistribution},
                    {path: 'wlan', name: 'publish-wlan', component: PublishWlan},
                    {path: 'digital', name: 'publish-digital', component: PublishDigital},
                    {path: 'analog', name: 'publish-analog', component: PublishAnalog},
                    {path: 'namensschilder', name: 'publish-namensschilder', component: PublishNameTags},
                    {path: 'orders', name: 'publish-orders', component: PublishOrders},
                    {path: 'powerpoint', name: 'publish-powerpoint', component: PublishPowerPoint},
                    {path: 'logos', name: 'publish-logos', component: Logos},
                ],
            },
            {
                path: 'live',
                component: EventDayShell,
                redirect: {name: 'live-cockpit'},
                children: [
                    {path: 'cockpit', name: 'live-cockpit', component: EventDayCockpitDesktop},
                    {path: 'cockpit-app', name: 'live-cockpit-app', component: EventDayCockpit},
                    {path: 'check-in', name: 'live-check-in', component: EventDayCheckIn},
                ],
            },
            {path: 'slots', redirect: '/plan/schedule/slots'},
            {path: 'profile', component: Profile},
            {path: 'access', component: AccessManagement},
            {path: 'event-admin', redirect: '/plan/admin/event-admin'},
            // Lazy-load Admin — one component for all sections so tab state stays mounted
            {path: 'admin', redirect: `/plan/admin/${ADMIN_DEFAULT_SECTION}`},
            {path: 'admin/:section', component: () => import('@/components/Admin.vue')},
            {path: 'presentation', redirect: '/plan/publish/digital'},
            {path: 'preview/:planId', component: Preview, props: true},
            {path: 'editSlide/:slideId', component: EditSlide, props: true},
        ]
    },
    // Redirect old routes to new plan/ prefixed routes
    {path: '/overview', redirect: '/plan/overview'},
    {path: '/event', redirect: '/plan/overview'},
    {path: '/schedule', redirect: '/plan/schedule'},
    {path: '/schedule/blocks', redirect: '/plan/schedule/free'},
    {path: '/schedule/integration', redirect: '/plan/schedule/integration'},
    {path: '/schedule/times', redirect: '/plan/schedule/times'},
    {path: '/schedule/afternoon', redirect: '/plan/schedule/afternoon'},
    {path: '/schedule/expert', redirect: '/plan/schedule/expert'},
    {path: '/schedule/protected', redirect: '/plan/schedule/protected'},
    {path: '/schedule/free', redirect: '/plan/schedule/free'},
    {path: '/slots', redirect: '/plan/schedule/slots'},
    {path: '/schedule/slots', redirect: '/plan/schedule/slots'},
    {path: '/teams', redirect: '/plan/teams'},
    {path: '/teams/explore', redirect: '/plan/teams/explore'},
    {path: '/teams/challenge', redirect: '/plan/teams/challenge'},
    {path: '/teams/future8', redirect: '/plan/teams/future_8'},
    {path: '/logos', redirect: '/plan/publish/logos'},
    {path: '/events', redirect: '/plan/overview'},
    {path: '/rooms', redirect: '/plan/rooms'},
    {path: '/publish', redirect: '/plan/publish'},
    {path: '/publish/wlan', redirect: '/plan/publish/wlan'},
    {path: '/publish/digital', redirect: '/plan/publish/digital'},
    {path: '/publish/analog', redirect: '/plan/publish/analog'},
    {path: '/publish/namensschilder', redirect: '/plan/publish/namensschilder'},
    {path: '/publish/logos', redirect: '/plan/publish/logos'},
    {path: '/event-day', redirect: '/plan/live/cockpit'},
    {path: '/live', redirect: '/plan/live/cockpit'},
    {path: '/admin', redirect: '/plan/admin'},
    {path: '/presentation', redirect: '/plan/publish/digital'},
    {path: '/preview/:planId', redirect: to => `/plan/preview/${to.params.planId}`},
    {path: '/editSlide/:slideId', redirect: to => `/plan/editSlide/${to.params.slideId}`},

    // Public slug-based routes (must be after all specific routes)
    {path: '/:slug/check-in', component: CheckInReception, props: true, meta: {public: true}},
    {path: '/:slug/cockpit', component: CockpitApp, props: true, meta: {public: true}},
    // Past seasons keep their plans reachable under the season year (handson.tools/2025/aachen).
    {path: '/:year(\\d{4})/:slug', component: PublicEvent, props: true, meta: {public: true}},
    {path: '/:slug', component: PublicEvent, props: true, meta: {public: true}},
    unauthorizedRoute,
];

const router = createRouter({
    history: createWebHistory(),
    routes: isScoreHost() ? scoreHostRoutes : flowRoutes,
});

/** FLOW paths leave the SCORE host; inside FLOW they stay a router redirect. */
function nextFlow(next, path) {
    if (!isScoreHost()) {
        next(path)
        return
    }
    window.location.assign(flowUrl(path))
    next(false)
}

// One login for every navigation. A second init throws, and reloading on that
// error bounces a signed-in session between this host and SSO forever.
let plannerLogin = null

function ensurePlannerLogin() {
    if (plannerLogin) return plannerLogin
    if (keycloak.authenticated) return Promise.resolve(true)
    if (keycloak.didInitialize) {
        return keycloak.login().then(() => false)
    }

    const redirectUri = window.location.origin + window.location.pathname + window.location.search
    plannerLogin = keycloak.init({
        onLoad: 'login-required',
        checkLoginIframe: false,
        pkceMethod: 'S256',
        redirectUri,
    }).then((authenticated) => {
        if (authenticated && keycloak.token) {
            localStorage.setItem('kc_token', keycloak.token)
            setInterval(() => {
                keycloak.updateToken(60).then(refreshed => {
                    if (refreshed) {
                        localStorage.setItem('kc_token', keycloak.token)
                    }
                })
            }, 10000)
        }
        return Boolean(authenticated)
    }).catch((error) => {
        console.error('Keycloak initialization failed:', error)
        plannerLogin = null
        return false
    })
    return plannerLogin
}

// Create pinia instance early so it can be used in router guard
const pinia = createPinia()
setActivePinia(pinia)

function isTodayWithinEvent(event) {
    if (!event?.date) return false

    const start = dayjs(event.date).startOf('day')
    if (!start.isValid()) return false

    const eventDays = Math.max(Number(event.days || 1), 1)
    const end = start.add(eventDays - 1, 'day').endOf('day')
    const now = dayjs()

    return !now.isBefore(start) && !now.isAfter(end)
}

router.beforeEach(async (to, from, next) => {
    const scorPath = isScorePath(to.path)

    // Allow public routes (including unauthorized page)
    if (to.meta?.public || to.path === '/unauthorized') {
        if (!scorPath) {
            await useProgramsStore().ensureLoaded()
        }
        next();
        return;
    }

    // SCORE can open with a local event account. HERO login stays optional there.
    if (scorPath && !keycloak.authenticated) {
        try {
            await keycloak.init({onLoad: 'check-sso', pkceMethod: 'S256'});
        } catch (error) {
            console.error('Keycloak initialization failed:', error);
        }
        if (!keycloak.authenticated) {
            next();
            return;
        }
    }

    // Handle authentication. Do not reload here: a reload with an SSO session
    // is an instant round trip and never settles.
    if (!keycloak.authenticated) {
        const authenticated = await ensurePlannerLogin()
        if (!authenticated) {
            next(false)
            return
        }
    }

    if (to.path === '/' && !scorPath) {
        next('/plan/overview')
        return
    }

    // Ensure token is in localStorage - even if already authenticated
    // This is needed because the token might not be in localStorage from a previous session
    if (keycloak.authenticated && keycloak.token) {
        localStorage.setItem('kc_token', keycloak.token);
    }

    const apps = useApps()
    await apps.ensure()
    if ((to.path.startsWith('/plan') || to.path === '/overview') && !apps.canFlow.value && apps.canScor.value) {
        next(scorePath())
        return
    }
    if (scorPath && !apps.canScor.value && apps.canFlow.value) {
        nextFlow(next, '/plan/overview')
        return
    }
    if (apps.canFlow.value) {
        await useProgramsStore().ensureLoaded()
    }

    if (to.path === '/plan/admin/event-admin' || to.path === '/plan/event-admin') {
        const parsed = keycloak.tokenParsed || {}
        const roles = [
            ...(parsed.realm_access?.roles || []),
            ...(parsed.resource_access?.flow?.roles || []),
        ]
        if (!roles.includes('flow_admin') && !roles.includes('flow-admin')) {
            next('/plan/overview')
            return
        }
    }

    // Check if event is selected for non-public routes (pop-outs carry their own plan id)
    if (
        !to.meta?.popout &&
        to.path !== '/plan/profile' &&
        to.path !== '/plan/access' &&
        to.path !== '/plan/admin/event-admin' &&
        to.path.startsWith('/plan')
    ) {
        // Use the store - pinia is already active
        const eventStore = useEventStore();

        if (!eventStore.selectedEvent) {
            await eventStore.fetchSelectedEvent();
        } else {
            await eventStore.validateSelectedEventSeason();
        }

        // No event yet: the overview opens the event picker and cannot be left until one is chosen
        if (!eventStore.selectedEvent) {
            if (to.path === '/plan/overview') {
                next();
            } else {
                next('/plan/overview');
            }
            return;
        }

        // Day-of default view: on first load, open am Tag instead of Übersicht
        const isInitialNavigation = from.matched.length === 0
        if (isInitialNavigation && to.path === '/plan/overview' && isTodayWithinEvent(eventStore.selectedEvent)) {
            next('/plan/live/cockpit')
            return
        }
    }

    next();
});

router.afterEach((to) => {
    const score = isScorePath(to.path)
    document.title = score ? 'SCORE' : 'FLOW - Flexibles OrganisationsWerkzeug'
    const icon = document.querySelector('link[rel="icon"]')
    if (icon) icon.setAttribute('href', score ? '/wise-icon.png' : '/favicon.ico')
})

const app = createApp(App)

registerSW({immediate: true})

axios.defaults.baseURL = '/api'
axios.defaults.withCredentials = true

app.config.globalProperties.$axios = axios
axios.interceptors.request.use(config => {
    // Only set Content-Type for JSON requests, not FormData
    if (config.method === "post" && !(config.data instanceof FormData)) {
        config.headers["Content-Type"] = "application/json"
    }
    const token = localStorage.getItem('kc_token') || localStorage.getItem('scor_token')
    if (token) {
        config.headers.Authorization = `Bearer ${token}`
    }
    return config
})

// Response interceptor to handle 403 Forbidden errors
axios.interceptors.response.use(
    response => response,
    error => {
        if (error.response?.status === 403 && error.response?.data?.code === 'app_access_denied') {
            if (error.config?.skipAppRedirect) {
                return Promise.reject(error)
            }
            const deniedApp = error.response.data?.app === 'scor' ? 'scor' : 'flow'
            const onScor = isScorePath(window.location.pathname)
            if (deniedApp === 'flow' && onScor) {
                return Promise.reject(error)
            }
            if (window.location.pathname !== '/unauthorized') {
                window.location.href = '/unauthorized?app=' + deniedApp
            }
        }
        return Promise.reject(error)
    }
)

dayjs.locale('de')

app.use(router)
app.use(pinia)

// The first navigation stays on the start location until beforeEach finishes
// (public catalog load, SCORE check-sso, FLOW login). Mounting earlier paints
// that empty route, which has no meta and therefore the full FLOW shell.
router.isReady().finally(() => {
    app.mount('#app')
})
