export const MEDIA_UPLOAD_SYNC_TAG = 'media-upload';

type SyncRegistration = ServiceWorkerRegistration & {
  sync?: { register(tag: string): Promise<void> };
};

/** Registers the same-origin service worker that finishes started uploads after the page closes (Background Sync). */
export async function registerMediaUploadWorker(url: string): Promise<void> {
  if (typeof navigator === 'undefined' || !('serviceWorker' in navigator)) {
    return;
  }

  await navigator.serviceWorker.register(url, { scope: '/', type: 'module' }).catch(() => undefined);
}

export type MediaWorkerStatus = {
  serviceWorker: boolean;
  backgroundSync: boolean;
  locks: boolean;
  indexedDb: boolean;
  registration: 'none' | 'installing' | 'waiting' | 'active';
  scope: string | null;
};

/** What this browser can do for background uploads, and whether the worker at `url` is registered. */
export async function readMediaWorkerStatus(url: string): Promise<MediaWorkerStatus> {
  const serviceWorker = typeof navigator !== 'undefined' && 'serviceWorker' in navigator;
  const registration = serviceWorker
    ? await navigator.serviceWorker.getRegistration(url).catch(() => undefined)
    : undefined;

  return {
    serviceWorker,
    backgroundSync: typeof window !== 'undefined' && 'SyncManager' in window,
    locks: typeof navigator !== 'undefined' && Boolean(navigator.locks),
    indexedDb: typeof indexedDB !== 'undefined',
    registration: registration?.active
      ? 'active'
      : registration?.waiting
        ? 'waiting'
        : registration?.installing
          ? 'installing'
          : 'none',
    scope: registration?.scope ?? null,
  };
}

export function requestBackgroundUpload(): void {
  if (typeof navigator === 'undefined' || !('serviceWorker' in navigator)) {
    return;
  }

  void navigator.serviceWorker.ready
    .then((registration) => (registration as SyncRegistration).sync?.register(MEDIA_UPLOAD_SYNC_TAG))
    .catch(() => undefined);
}

/** Runs `task` only when no other tab or the worker is uploading the same file. */
export async function withMediaLock(name: string, task: () => Promise<void>): Promise<void> {
  if (typeof navigator === 'undefined' || !navigator.locks) {
    return task();
  }

  await navigator.locks.request(name, { ifAvailable: true }, async (lock) => {
    if (lock) {
      await task();
    }
  });
}
