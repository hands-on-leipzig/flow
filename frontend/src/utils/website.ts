import axios from 'axios';

/** The address as a browser can open it, or empty if there is none. Without a scheme it gets https://. */
export function websiteAddress(input: unknown): string {
  const text = String(input ?? '').trim();
  if (!text) return '';
  try {
    const url = new URL(/^[a-z][a-z\d+.-]*:\/\//i.test(text) ? text : `https://${text}`);
    const usable = ['http:', 'https:'].includes(url.protocol) && !url.hostname.includes('%');
    return usable ? url.href : '';
  } catch {
    return '';
  }
}

/** Public page of the event, on the host FLOW runs on right now. */
export async function publicPageUrl(event: { id: number, link?: string | null }): Promise<string> {
  const link = event.link || (await axios.get(`/publish/link/${event.id}`)).data.link;
  return window.location.origin + new URL(link, window.location.origin).pathname;
}
