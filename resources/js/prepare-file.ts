export type PreparedFile = {
  file: Blob;
  sha256: string;
  partSha256: string[];
  /** First bytes of the file, base64, for the server's magic-byte check. */
  header: string;
};

export type PrepareOptions = {
  partSize: number;
  headerBytes: number;
  maxEdge: number | null;
};

/** Shrinks the image when the purpose asks for it, then hashes the whole file and each part. */
export async function prepareFile(file: Blob, options: PrepareOptions): Promise<PreparedFile> {
  const prepared = options.maxEdge ? await downscaleImage(file, options.maxEdge) : file;
  const partSha256: string[] = [];

  for (let offset = 0; offset < prepared.size; offset += options.partSize) {
    partSha256.push(await sha256Hex(prepared.slice(offset, offset + options.partSize)));
  }

  return {
    file: prepared,
    sha256: await sha256Hex(prepared),
    partSha256,
    header: await base64Head(prepared, options.headerBytes),
  };
}

export function partCount(size: number, partSize: number): number {
  return Math.max(1, Math.ceil(size / partSize));
}

/**
 * Re-encodes as JPEG when the longest edge is over `maxEdge`. EXIF orientation is applied, so
 * the pixels end upright and the rotation tag is no longer needed.
 */
export async function downscaleImage(file: Blob, maxEdge: number): Promise<Blob> {
  const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
  const scale = maxEdge / Math.max(bitmap.width, bitmap.height);

  if (scale >= 1) {
    bitmap.close();
    return file;
  }

  const width = Math.round(bitmap.width * scale);
  const height = Math.round(bitmap.height * scale);
  const canvas = new OffscreenCanvas(width, height);
  canvas.getContext('2d')?.drawImage(bitmap, 0, 0, width, height);
  bitmap.close();

  return canvas.convertToBlob({ type: 'image/jpeg', quality: 0.9 });
}

async function sha256Hex(blob: Blob): Promise<string> {
  const digest = await crypto.subtle.digest('SHA-256', await blob.arrayBuffer());
  return [...new Uint8Array(digest)].map((byte) => byte.toString(16).padStart(2, '0')).join('');
}

async function base64Head(blob: Blob, bytes: number): Promise<string> {
  const head = new Uint8Array(await blob.slice(0, bytes).arrayBuffer());
  let binary = '';
  head.forEach((byte) => {
    binary += String.fromCharCode(byte);
  });
  return btoa(binary);
}
