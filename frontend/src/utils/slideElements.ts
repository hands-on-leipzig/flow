import {rewriteImageSrcs} from '@/utils/sameOriginSrc';

/**
 * The own elements of a slide as fabric JSON.
 * Older slides also store a background image or colour; the background comes from the season, so both are left out.
 * All texts have the font of the online schedule.
 */
export function slideElements(stored: unknown): {objects: any[], [key: string]: unknown} {
  let value: any = stored;
  if (typeof value === 'string') {
    try {
      value = JSON.parse(value);
    } catch {
      value = null;
    }
  }
  const {backgroundImage: _image, background: _color, ...own} = copyOf(value);
  return rewriteImageSrcs({...own, objects: Array.isArray(own.objects) ? own.objects : []});
}

function copyOf(value: unknown): any {
  if (!value || typeof value !== 'object') return {};
  return JSON.parse(JSON.stringify(value), (key, entry) => key === 'fontFamily' ? 'Uniform' : entry);
}
