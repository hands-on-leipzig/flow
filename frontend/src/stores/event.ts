import {defineStore} from 'pinia'
import axios from "axios"
import FllEvent  from "@/models/FllEvent"
import {DrahtService} from "@/services/drahtService"
import {usePlanCacheStore} from '@/stores/planCache'
import {useNoticeStore} from '@/stores/notice'
import {setEventProgramLogos} from '@/utils/images'

interface EventStoreState {
  selectedEvent: FllEvent | null
  selectedEventId?: number
  readiness: any | null
  staleSeasonCleared: boolean
  currentSeasonId: number | null
  /** Year of the current season, to tell past from future seasons; null until loaded. */
  currentSeasonYear: number | null
  /** FLOW events the user can open in the current season; null until loaded. */
  currentSeasonEventCount: number | null
}

let currentSeasonIdRequest: Promise<number | null> | null = null
let currentSeasonEventCountRequest: Promise<number | null> | null = null

export const useEventStore = defineStore('event', {
    state: (): EventStoreState => ({
        selectedEvent: null,
        readiness: null,
        staleSeasonCleared: false,
        currentSeasonId: null,
        currentSeasonYear: null,
        currentSeasonEventCount: null,
    }),

    getters: {
        getSelectedEvent: (state) => state.selectedEvent,
    },

    actions: {
        clearSelectedEvent() {
            this.selectedEvent = null
            this.selectedEventId = undefined
            this.readiness = null
            setEventProgramLogos([])
        },

        async fetchCurrentSeasonId(): Promise<number | null> {
            if (this.currentSeasonId !== null) {
                return this.currentSeasonId
            }

            if (currentSeasonIdRequest) {
                return currentSeasonIdRequest
            }

            currentSeasonIdRequest = (async () => {
                try {
                    const { data } = await axios.get<{ id: number; year?: number | null }>('/current-season')
                    this.currentSeasonYear = data.year ?? null
                    this.currentSeasonId = data.id
                    return data.id
                } catch (error) {
                    console.error('Failed to fetch current season', error)
                    return null
                } finally {
                    currentSeasonIdRequest = null
                }
            })()
            return currentSeasonIdRequest
        },

        async fetchCurrentSeasonEventCount(): Promise<number | null> {
            if (this.currentSeasonEventCount !== null) {
                return this.currentSeasonEventCount
            }
            if (currentSeasonEventCountRequest) {
                return currentSeasonEventCountRequest
            }

            currentSeasonEventCountRequest = (async () => {
                try {
                    const seasonId = await this.fetchCurrentSeasonId()
                    if (seasonId === null) return null
                    const {data} = await axios.get('/events/selectable', {params: {season: seasonId}})
                    const groups = Array.isArray(data) ? data : Object.values(data ?? {})
                    const count = groups.reduce((sum: number, group: any) => {
                        const events = group?.events
                        const list = Array.isArray(events) ? events : Object.values(events ?? {})
                        return sum + list.length
                    }, 0)
                    this.currentSeasonEventCount = count
                    return count
                } catch (error) {
                    console.error('Failed to count events of the current season', error)
                    return null
                } finally {
                    currentSeasonEventCountRequest = null
                }
            })()
            return currentSeasonEventCountRequest
        },

        isEventFromCurrentSeason(event: FllEvent, currentSeasonId: number): boolean {
            const eventSeasonId = typeof event.season === 'object'
                ? (event.season as { id: number }).id
                : event.season

            return eventSeasonId === currentSeasonId
        },

        async clearStaleSeasonSelection() {
            try {
                await axios.delete('/user/selected-event')
            } catch (error) {
                console.error('Failed to clear stale season selection', error)
            }
            this.clearSelectedEvent()
            this.staleSeasonCleared = true
        },

        async validateSelectedEventSeason(): Promise<boolean> {
            // Past and future seasons are allowed for viewing/switching.
            return !!this.selectedEvent
        },

        async fetchSelectedEvent() {
            try {
                const response = await axios.get<any>('/user/selected-event')

                if (response.data.cleared_stale_season) {
                    await this.clearStaleSeasonSelection()
                    return
                }

                // Check if there's actually an event selected
                if (response.data.selected_event === null || !response.data.id) {
                    this.clearSelectedEvent()
                    return
                }

                const event = new FllEvent(response.data)

                // Fetch DRAHT team data
                if (event.id) {
                    await this.loadDrahtTeamData(event)
                }

                this.selectedEvent = event
                setEventProgramLogos(event.programs)
                this.staleSeasonCleared = false
            } catch (error) {
                console.error('Failed to fetch selected event', error)
                this.clearSelectedEvent()
            }
        },

        async setSelectedEvent(eventId: number) {
            try {
                await axios.post('/user/selected-event', {event_id: eventId})
                this.selectedEventId = eventId

                // Also load the event object
                const eventResponse = await axios.get<any>(`/api/events/${eventId}`)
                const event = new FllEvent(eventResponse.data)
                
                // Fetch DRAHT team data
                await this.loadDrahtTeamData(event)
                
                this.selectedEvent = event
                setEventProgramLogos(event.programs)
            } catch (error) {
                console.error('Failed to update selected event', error)
            }
        },
        
        async loadDrahtTeamData(event: FllEvent) {
            try {
                // getTeamCounts is in-flight-deduped; draht-data goes through planCache
                const teamCounts = await DrahtService.getTeamCounts(event.id)
                event.drahtTeamsExplore = teamCounts.exploreCount
                event.drahtTeamsChallenge = teamCounts.challengeCount
                event.hasTeamDiscrepancy = teamCounts.hasDiscrepancy
                event.discrepancyByProgram = teamCounts.discrepancyByProgram
                event.drahtCapacityExplore = teamCounts.exploreCapacity
                event.drahtCapacityChallenge = teamCounts.challengeCapacity

                if (this.selectedEvent && this.selectedEvent.id === event.id) {
                    this.$patch({
                        selectedEvent: {
                            ...this.selectedEvent,
                            drahtTeamsExplore: teamCounts.exploreCount,
                            drahtTeamsChallenge: teamCounts.challengeCount,
                            hasTeamDiscrepancy: teamCounts.hasDiscrepancy,
                            discrepancyByProgram: teamCounts.discrepancyByProgram,
                            drahtCapacityExplore: teamCounts.exploreCapacity,
                            drahtCapacityChallenge: teamCounts.challengeCapacity
                        }
                    })
                }
            } catch (error) {
                console.error('Failed to load DRAHT team data:', error)
                event.drahtTeamsExplore = 0
                event.drahtTeamsChallenge = 0
                event.hasTeamDiscrepancy = false
                event.discrepancyByProgram = {}
                event.drahtCapacityExplore = 0
                event.drahtCapacityChallenge = 0

                if (this.selectedEvent && this.selectedEvent.id === event.id) {
                    this.$patch({
                        selectedEvent: {
                            ...this.selectedEvent,
                            drahtTeamsExplore: 0,
                            drahtTeamsChallenge: 0,
                            hasTeamDiscrepancy: false,
                            discrepancyByProgram: {},
                            drahtCapacityExplore: 0,
                            drahtCapacityChallenge: 0
                        }
                    })
                }
            }
        },

        async refreshDrahtTeamData() {
            if (this.selectedEvent) {
                usePlanCacheStore().invalidateDraht()
                await this.loadDrahtTeamData(this.selectedEvent)
            }
        },

        async updateTeamDiscrepancyStatus() {
            if (this.selectedEvent) {
                await this.loadDrahtTeamData(this.selectedEvent)
            }
        },
    
        async refreshReadiness(eventId: number) {
            const noticeRefresh = useNoticeStore().refresh(eventId)
            try {
                const { data } = await axios.get(`/export/ready/${eventId}`)
                this.readiness = data
                await noticeRefresh
                return data
            } catch (error) {
                console.error('Failed to refresh readiness:', error)
                this.readiness = null
                await noticeRefresh
                return null
            }
        },
    },
})