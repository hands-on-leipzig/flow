import {rewriteImageSrcs} from '@/utils/sameOriginSrc';

/**
 * The own elements of a slide as fabric JSON.
 * Older slides also store a background image or colour; the background comes from the season, so both are left out.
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
  return value && typeof value === 'object' ? JSON.parse(JSON.stringify(value)) : {};
}
