/**
 * Same-origin route to the Online-Zeitplan, for leaving the day apps. It is the public page with
 * ?zeitplan=1; as long as the schedule is not published there, that page opens without it.
 */
export function onlineSchedulePath(
    publicLink: string | null | undefined,
    fallbackSlug: string,
): string | null {
  const page = publicPagePath(publicLink, fallbackSlug)
  return page ? `${page}?zeitplan=1` : null
}

function publicPagePath(raw: string | null | undefined, fallbackSlug: string): string | null {
  if (raw) {
    if (/^https?:\/\//i.test(raw)) {
      try {
        return new URL(raw).pathname
      } catch {
        /* ignore */
      }
    }
    const path = raw.replace(/^\//, '').trim()
    if (path) return `/${path}`
  }
  const slug = fallbackSlug.trim()
  return slug ? `/${slug}` : null
}
