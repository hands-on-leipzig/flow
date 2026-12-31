import axios from 'axios'

export type SurfaceKind = 'form_volunteer' | 'form_team' | 'app_check_in' | 'app_cockpit' | 'online_schedule' | 'results'

export function isPlannerPreview(): boolean {
  const q = new URLSearchParams(window.location.search)
  if (q.has('preview') || q.has('_pv')) return true
  try {
    return window.self !== window.top
      && window.top !== null
      && window.location.hostname === window.top.location.hostname
  } catch {
    return false
  }
}

export function withPreviewQuery(url: string): string {
  if (!url) return url
  return url.includes('?') ? `${url}&preview=1` : `${url}?preview=1`
}

export function logOneLinkAccess(eventId: number): void {
  if (isPlannerPreview()) return
  axios.post('/one-link-access', {event_id: eventId}).catch((err) => {
    console.error('Failed to log access:', err)
  })
}

export function logSurfaceAccess(eventId: number, kind: SurfaceKind): void {
  if (isPlannerPreview()) return
  axios.post('/surface-access', {event_id: eventId, kind}).catch((err) => {
    console.error('Failed to log access:', err)
  })
}

/** Random number per event and browser, so one device cannot be followed across events. */
export function displayDeviceId(eventId: number): string {
  const key = `flow:display-device:${eventId}`
  try {
    localStorage.removeItem('flow:display-device')
    const existing = localStorage.getItem(key)
    if (existing && /^[0-9a-fA-F-]{36}$/.test(existing)) return existing
    const id = crypto.randomUUID()
    localStorage.setItem(key, id)
    return id
  } catch {
    return crypto.randomUUID()
  }
}

export function beatDisplay(eventId: number): void {
  if (isPlannerPreview()) return
  if (document.visibilityState === 'hidden') return
  axios.post('/display-heartbeat', {
    event_id: eventId,
    device_id: displayDeviceId(eventId),
  }).catch((err) => {
    console.error('Failed to log access:', err)
  })
}
