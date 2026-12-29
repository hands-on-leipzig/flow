/** Longest side of a photo on a slide; enough for a Full HD display. */
const MAX_SIDE = 1920;
/** The server takes 2 MB. */
const MAX_BYTES = 1.9 * 1024 * 1024;

/**
 * The photo as it is uploaded: scaled down and drawn anew, which also drops the metadata such as the location.
 * Rejects if the browser cannot read the file.
 */
export async function shrinkImage(file: File): Promise<File> {
  const url = URL.createObjectURL(file);
  try {
    const image = new Image();
    image.src = url;
    await image.decode();
    if (!image.naturalWidth || !image.naturalHeight) throw new Error('Bild ohne Größe');

    const canvas = document.createElement('canvas');
    let side = Math.min(MAX_SIDE, Math.max(image.naturalWidth, image.naturalHeight));
    draw(canvas, image, side);
    const type = file.type !== 'image/jpeg' && hasTransparency(canvas) ? 'image/png' : 'image/jpeg';

    let blob = await toBlob(canvas, type);
    while (blob.size > MAX_BYTES && side > 400) {
      side = Math.round(side * 0.8);
      draw(canvas, image, side);
      blob = await toBlob(canvas, type);
    }
    const name = file.name.replace(/\.[^.]*$/, '') + (type === 'image/png' ? '.png' : '.jpg');
    return new File([blob], name, {type});
  } finally {
    URL.revokeObjectURL(url);
  }
}

function draw(canvas: HTMLCanvasElement, image: HTMLImageElement, side: number) {
  const scale = side / Math.max(image.naturalWidth, image.naturalHeight);
  canvas.width = Math.max(1, Math.round(image.naturalWidth * scale));
  canvas.height = Math.max(1, Math.round(image.naturalHeight * scale));
  const context = canvas.getContext('2d')!;
  context.imageSmoothingQuality = 'high';
  context.drawImage(image, 0, 0, canvas.width, canvas.height);
}

function hasTransparency(canvas: HTMLCanvasElement): boolean {
  const {data} = canvas.getContext('2d')!.getImageData(0, 0, canvas.width, canvas.height);
  for (let i = 3; i < data.length; i += 4) {
    if (data[i] < 255) return true;
  }
  return false;
}

function toBlob(canvas: HTMLCanvasElement, type: string): Promise<Blob> {
  return new Promise((resolve, reject) => {
    canvas.toBlob((blob) => blob ? resolve(blob) : reject(new Error('Bild nicht lesbar')), type, 0.85);
  });
}
