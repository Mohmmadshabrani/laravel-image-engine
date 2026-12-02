import { requestBackgroundUpload, withMediaLock } from './background';
import { createMediaUploadStore } from './media-store';
import { prepareFile } from './prepare-file';
import { createSessionApi, type SessionApi } from './session-api';
import { createTokenApi, sendPart } from './transfer';
import { MediaUploadEngine } from './upload-engine';

export type PageUploadEngineOptions = {
  /** Session calls. Defaults to `fetch` against `sessionUrl`; pass your own to reuse an HTTP client. */
  session?: SessionApi;
  sessionUrl?: string;
  tokenUrl?: string;
  /** IndexedDB database of the queue. The service worker must use the same name. */
  databaseName?: string;
};

/** The upload queue of a page, wired to the browser: IndexedDB, Web Locks, Background Sync. */
export function createPageUploadEngine(options: PageUploadEngineOptions = {}): MediaUploadEngine {
  const session = options.session ?? createSessionApi(options.sessionUrl);
  const token = createTokenApi(options.tokenUrl);

  return new MediaUploadEngine({
    store: createMediaUploadStore(options.databaseName),
    loadPolicies: session.loadPolicies,
    start: session.start,
    cancel: session.cancel,
    getParts: token.getParts,
    complete: token.complete,
    sendPart,
    prepare: prepareFile,
    withLock: withMediaLock,
    onQueued: requestBackgroundUpload,
  });
}
