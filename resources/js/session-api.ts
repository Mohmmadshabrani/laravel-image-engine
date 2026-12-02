import { UploadHttpError } from './transfer';
import type { MediaPolicies, MediaUploadPlan, StartMediaUploadPayload } from './types';

export const DEFAULT_SESSION_URL = '/api/media';

/** The calls that need the signed-in user's session. Page only, never the service worker. */
export type SessionApi = {
  loadPolicies(): Promise<MediaPolicies>;
  /** Rejects with an `UploadHttpError` so the queue can tell a final refusal (403, 422) from a retry. */
  start(payload: StartMediaUploadPayload): Promise<MediaUploadPlan>;
  cancel(mediaId: string): Promise<void>;
};

/** Session routes over `fetch`, signed with Laravel's `XSRF-TOKEN` cookie. */
export function createSessionApi(baseUrl: string = DEFAULT_SESSION_URL): SessionApi {
  return {
    loadPolicies: () => sessionRequest<MediaPolicies>('GET', `${baseUrl}/policies`),
    start: (payload) => sessionRequest<MediaUploadPlan>('POST', baseUrl, payload),
    cancel: async (mediaId) => {
      await sessionRequest<null>('DELETE', `${baseUrl}/${mediaId}`);
    },
  };
}

async function sessionRequest<T>(method: string, url: string, payload?: unknown): Promise<T> {
  const xsrf = typeof document === 'undefined' ? undefined : document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/)?.[1];
  let response: Response;

  try {
    response = await fetch(url, {
      method,
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...(payload === undefined ? {} : { 'Content-Type': 'application/json' }),
        ...(xsrf ? { 'X-XSRF-TOKEN': decodeURIComponent(xsrf) } : {}),
      },
      body: payload === undefined ? undefined : JSON.stringify(payload),
    });
  } catch {
    throw new UploadHttpError(0, 'The connection dropped.');
  }

  const body: unknown = await response.json().catch(() => null);

  if (!response.ok) {
    throw new UploadHttpError(response.status, errorMessage(body) ?? `Request failed (${response.status}).`, body);
  }

  return body as T;
}

/** The first validation message of a Laravel error body, otherwise its `message`. */
function errorMessage(body: unknown): string | null {
  const data = body as { message?: string; errors?: Record<string, string[]> } | null;

  return Object.values(data?.errors ?? {}).flat()[0] ?? data?.message ?? null;
}
