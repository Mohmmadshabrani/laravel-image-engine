import type { Media, MediaPartUrl, MediaUploadPlan } from './types';

export const DEFAULT_TOKEN_URL = '/api/media-uploads';

/** An HTTP answer the queue decides on: retry, resume, or give up with the server's reason. */
export class UploadHttpError extends Error {
  constructor(
    readonly status: number,
    message: string,
    readonly body: unknown = null,
  ) {
    super(message);
  }
}

export type TokenApi = {
  getParts(mediaId: string, token: string, signal?: AbortSignal): Promise<MediaUploadPlan>;
  complete(mediaId: string, token: string, signal?: AbortSignal): Promise<Media>;
};

/**
 * Token routes. They take no session or CSRF token, so the page and the service worker use
 * the same calls.
 */
export function createTokenApi(baseUrl: string = DEFAULT_TOKEN_URL): TokenApi {
  return {
    getParts: (mediaId, token, signal) =>
      tokenRequest<MediaUploadPlan>('GET', `${baseUrl}/${mediaId}/parts`, token, signal),
    complete: (mediaId, token, signal) =>
      tokenRequest<Media>('POST', `${baseUrl}/${mediaId}/complete`, token, signal),
  };
}

/** PUTs one part to its signed URL. Uses XHR where it exists so the page can show byte progress. */
export function sendPart(
  part: MediaPartUrl,
  body: Blob,
  onProgress: (sentBytes: number) => void,
  signal?: AbortSignal,
): Promise<void> {
  if (typeof XMLHttpRequest === 'undefined') {
    return fetch(part.url, { method: 'PUT', headers: part.headers, body, signal }).then((response) => {
      if (!response.ok) {
        throw new UploadHttpError(response.status, `Part ${part.number} was refused (${response.status}).`);
      }
      onProgress(body.size);
    });
  }

  return new Promise((resolve, reject) => {
    const request = new XMLHttpRequest();
    request.open('PUT', part.url);
    Object.entries(part.headers).forEach(([name, value]) => request.setRequestHeader(name, value));
    request.upload.onprogress = (event) => onProgress(event.loaded);
    request.onload = () => {
      if (request.status >= 200 && request.status < 300) {
        onProgress(body.size);
        resolve();
      } else {
        reject(new UploadHttpError(request.status, `Part ${part.number} was refused (${request.status}).`));
      }
    };
    request.onerror = () => reject(new UploadHttpError(0, 'The connection dropped.'));
    request.onabort = () => reject(new DOMException('Upload cancelled.', 'AbortError'));
    signal?.addEventListener('abort', () => request.abort(), { once: true });
    request.send(body);
  });
}

async function tokenRequest<T>(method: string, url: string, token: string, signal?: AbortSignal): Promise<T> {
  let response: Response;
  try {
    response = await fetch(url, {
      method,
      signal,
      credentials: 'omit',
      headers: { Accept: 'application/json', 'X-Media-Token': token },
    });
  } catch (error) {
    if (error instanceof DOMException && error.name === 'AbortError') {
      throw error;
    }
    throw new UploadHttpError(0, 'The connection dropped.');
  }

  const body: unknown = await response.json().catch(() => null);

  if (!response.ok) {
    const message = (body as { message?: string } | null)?.message ?? `Request failed (${response.status}).`;
    throw new UploadHttpError(response.status, message, body);
  }

  return body as T;
}
