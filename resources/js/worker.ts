/// <reference lib="webworker" />
import { MEDIA_UPLOAD_SYNC_TAG, withMediaLock } from './background';
import { createMediaUploadStore } from './media-store';
import { createTokenApi, sendPart } from './transfer';
import { MediaUploadEngine } from './upload-engine';

type SyncEvent = ExtendableEvent & { tag: string };

export type UploadWorkerOptions = {
  tokenUrl?: string;
  /** Must match the page's `databaseName`. */
  databaseName?: string;
};

/**
 * Call once at the top of your service worker file. On a Background Sync it finishes the
 * uploads the page already started; it has no fetch handler, so it never touches page requests.
 */
export function installUploadWorker(options: UploadWorkerOptions = {}): void {
  const worker = self as unknown as ServiceWorkerGlobalScope;

  worker.addEventListener('install', () => {
    void worker.skipWaiting();
  });

  worker.addEventListener('activate', (event) => {
    event.waitUntil(worker.clients.claim());
  });

  worker.addEventListener('sync', (event) => {
    const sync = event as SyncEvent;
    if (sync.tag === MEDIA_UPLOAD_SYNC_TAG) {
      sync.waitUntil(finishStartedUploads(options));
    }
  });
}

/**
 * Continues uploads the page already started (they carry a media token). Uploads that never
 * started need the page's session, so they wait for the page. Rejecting asks the browser to
 * fire the sync again later.
 */
async function finishStartedUploads(options: UploadWorkerOptions): Promise<void> {
  const token = createTokenApi(options.tokenUrl);
  const engine = new MediaUploadEngine({
    store: createMediaUploadStore(options.databaseName),
    loadPolicies: () => Promise.reject(new Error('Policies need the page session.')),
    start: null,
    cancel: null,
    getParts: token.getParts,
    complete: token.complete,
    sendPart,
    prepare: () => Promise.reject(new Error('Preparing needs the page.')),
    withLock: withMediaLock,
  });

  await engine.restore();
  await engine.whenIdle();

  if (engine.unfinished().some((item) => item.mediaId && item.token)) {
    throw new Error('Some uploads are still waiting; try again later.');
  }
}
