import {FabricImage, type StaticCanvas} from 'fabric';

/**
 * Fills the canvas with the elements of a slide. An image that is gone, for example a deleted photo,
 * is left out; Fabric alone would then show none of the elements.
 */
export async function loadSlideElements(canvas: StaticCanvas, elements: {objects: any[], [key: string]: unknown}) {
  try {
    await canvas.loadFromJSON(elements);
  } catch (e) {
    console.error('Folie mit fehlendem Bild:', e);
    await canvas.loadFromJSON({...elements, objects: await withoutMissingImages(elements.objects)});
  }
}

async function withoutMissingImages(objects: any[]): Promise<any[]> {
  const checked = await Promise.all(objects.map(async (object) => {
    if (Array.isArray(object.objects)) return {...object, objects: await withoutMissingImages(object.objects)};
    if (typeof object.src !== 'string') return object;
    return FabricImage.fromURL(object.src).then(() => object, () => null);
  }));
  return checked.filter(Boolean);
}
