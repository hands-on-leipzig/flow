export type EventScreen = {
  /** 1 is the screen every event has. */
  number: number
  name: string
  slideshow_id: number | null
  /** Shows the slides without background. */
  livestream: boolean
}

/** Address a display opens for this screen. */
export function screenLink(eventId: number, screen: EventScreen): string {
  const link = `${window.location.origin}/carousel/${eventId}`
  return screen.number === 1 ? link : `${link}/screen/${screen.number}`
}
