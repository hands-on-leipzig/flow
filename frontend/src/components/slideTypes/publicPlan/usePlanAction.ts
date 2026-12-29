import {ref, onMounted, onUnmounted, watch} from 'vue';
import axios from 'axios';
import type FllEvent from "../../../models/FllEvent";
import {resolvedAudienceSelection} from "@/models/abstractPublicPlanSlideContent";
import {isPlannerPreview} from "@/utils/usageCapture";

const POLL_MS = 60 * 1000;

export type PlanActionEndpoint = 'now' | 'next' | 'upcoming';

export interface PlanActionContent {
    joint: boolean;
    programs: number[];
    legacyRole?: number | null;
    room: number;
    interval?: number; // Used for "next" and "upcoming", ignored for "now"
    eventId: number;
}

/** HH:MM set by the preview clock. Null means the public carousel sends no time. */
export const previewClock = ref<string | null>(null);

export function setPreviewClock(value: string | null) {
    previewClock.value = value && /^\d{2}:\d{2}$/.test(value) ? value : null;
}

export function buildRequestParameters(content: PlanActionContent, event?: FllEvent): Record<string, string | number> {
    const selection = resolvedAudienceSelection(content, event);
    const params: Record<string, string | number> = {
        joint: selection.joint ? 1 : 0,
        programs: selection.programs.join(','),
        room: content.room,
        interval: content.interval ?? 30,
    };

    const clock = previewClock.value;
    const day = eventDayStamp(event);
    if (isPlannerPreview() && clock && day) {
        params.now = `${day} ${clock}`;
    }

    return params;
}

function getDateForEvent(event?: FllEvent): number {
    if (event?.days >= 2 && event?.date) {
        try {
            const eventDate = new Date(event.date);
            const today = new Date();

            today.setHours(0, 0, 0, 0);
            eventDate.setHours(0, 0, 0, 0);

            const diffTime = today.getTime() - eventDate.getTime();
            const diffDays = Math.round(diffTime / (1000 * 60 * 60 * 24));
            if (diffDays >= 1) {
                return 2;
            }
        } catch (e) {
            console.error('Error parsing event.date', e);
        }
    }
    return 1;
}

function eventDayStamp(event?: FllEvent): string | null {
    const raw = String(event?.date ?? '').slice(0, 10);
    if (!/^\d{4}-\d{2}-\d{2}$/.test(raw)) {
        return null;
    }
    if (getDateForEvent(event) !== 2) {
        return raw;
    }
    const [year, month, day] = raw.split('-').map(Number);
    const next = new Date(year, month - 1, day + 1);
    const m = String(next.getMonth() + 1).padStart(2, '0');
    const d = String(next.getDate()).padStart(2, '0');
    return `${next.getFullYear()}-${m}-${d}`;
}

/**
 * Loads the schedule of the event for the stored Übergreifend and program selection, now and every minute.
 * After an error the last result stays.
 */
export function usePlanActionWithPolling(
    content: PlanActionContent,
    endpoint: PlanActionEndpoint
) {
    const result = ref<any>(null);
    const event = ref<any>(null);

    async function refresh() {
        try {
            // The date and programs of the event are part of the request.
            event.value ??= await fetchEvent(content.eventId);
            const {data} = await axios.get(
                `/carousel/${content.eventId}/schedule/${endpoint}`,
                {params: buildRequestParameters(content, event.value)}
            );
            result.value = data;
        } catch (e) {
            console.error(e);
        }
    }

    watch(previewClock, refresh);

    let intervalId: ReturnType<typeof setInterval> | undefined;
    onMounted(() => {
        refresh();
        intervalId = setInterval(refresh, POLL_MS);
    });
    onUnmounted(() => clearInterval(intervalId));

    return {result, event};
}

async function fetchEvent(eventId: number) {
    try {
        const {data} = await axios.get('/events/public/' + eventId);
        return data;
    } catch (e) {
        console.error(e);
    }
    return null;
}
