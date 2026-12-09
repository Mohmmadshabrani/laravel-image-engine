import type { MediaUploadStore } from './media-store';
import type { PreparedFile, PrepareOptions } from './prepare-file';
import { UploadHttpError } from './transfer';
import type {
  Media,
  MediaPartUrl,
  MediaPolicies,
  MediaPolicy,
  MediaUploadPlan,
  SaveProblem,
  StartMediaUploadPayload,
  UploadItem,
  UploadSource,
} from './types';

export type UploadEngineDeps = {
  store: MediaUploadStore;
  loadPolicies: () => Promise<MediaPolicies>;
  /** Session calls; `null` in the service worker, which can only continue started uploads. */
  start: ((payload: StartMediaUploadPayload) => Promise<MediaUploadPlan>) | null;
  cancel: ((mediaId: string) => Promise<void>) | null;
  getParts: (mediaId: string, token: string, signal?: AbortSignal) => Promise<MediaUploadPlan>;
  complete: (mediaId: string, token: string, signal?: AbortSignal) => Promise<Media>;
  sendPart: (part: MediaPartUrl, body: Blob, onProgress: (sentBytes: number) => void, signal?: AbortSignal) => Promise<void>;
  prepare: (file: Blob, options: PrepareOptions) => Promise<PreparedFile>;
  /** Runs `task` only if no other tab or the service worker holds the same upload. */
  withLock?: (name: string, task: () => Promise<void>) => Promise<void>;
  /** Called after new bytes are queued, e.g. to ask for a background sync. */
  onQueued?: () => void;
  now?: () => number;
  random?: () => number;
  createKey?: () => string;
};

export type UploadEngineOptions = {
  concurrency: number;
  partConcurrency: number;
  maxAttempts: number;
  processingPollMs: number;
  processingPolls: number;
  maxAgeMs: number;
};

const DEFAULT_OPTIONS: UploadEngineOptions = {
  concurrency: 3,
  partConcurrency: 3,
  maxAttempts: 6,
  processingPollMs: 2000,
  processingPolls: 30,
  maxAgeMs: 24 * 60 * 60 * 1000,
};

const FINAL_STATES = new Set(['ready', 'failed', 'rejected']);
const RESUMABLE_STATES = new Set(['queued', 'preparing', 'starting', 'uploading', 'completing']);

/** Waiting time before retry `attempt` (1-based): 1 s, 2 s, 4 s … up to 30 s, plus up to 1 s of jitter. */
export function retryDelayMs(attempt: number, random: () => number = Math.random): number {
  return Math.min(30_000, 1000 * 2 ** (attempt - 1)) + Math.floor(random() * 1000);
}

/**
 * The upload queue. Framework-free so the page and the service worker run the same code; the
 * page renders `getSnapshot()` through `useSyncExternalStore`.
 */
export class MediaUploadEngine {
  private readonly items = new Map<string, UploadItem>();
  private readonly running = new Map<string, AbortController>();
  private readonly listeners = new Set<() => void>();
  private readonly options: UploadEngineOptions;
  private snapshot: UploadItem[] = [];
  private policies: Promise<MediaPolicies> | null = null;
  private timer: ReturnType<typeof setTimeout> | null = null;
  private restored: Promise<void> | null = null;

  constructor(
    private readonly deps: UploadEngineDeps,
    options: Partial<UploadEngineOptions> = {},
  ) {
    this.options = { ...DEFAULT_OPTIONS, ...options };
  }

  subscribe = (listener: () => void): (() => void) => {
    this.listeners.add(listener);
    return () => this.listeners.delete(listener);
  };

  getSnapshot = (): UploadItem[] => this.snapshot;

  /** Loads what an earlier page (or the service worker) left in the store and carries on. Runs once. */
  restore(): Promise<void> {
    this.restored ??= this.load();
    return this.restored;
  }

  private async load(): Promise<void> {
    const now = this.now();

    for (const stored of await this.deps.store.loadItems()) {
      if (now - stored.createdAt > this.options.maxAgeMs) {
        await this.deps.store.removeItem(stored.clientKey);
        continue;
      }

      const item: UploadItem = RESUMABLE_STATES.has(stored.state)
        ? { ...stored, state: 'queued', retryAt: null }
        : stored;
      this.items.set(item.clientKey, item);
    }

    this.emit();
    this.pump();
  }

  async add(files: File[], source: UploadSource): Promise<UploadItem[]> {
    const policy = await this.policyFor(source.purpose).catch(() => undefined);
    const added: UploadItem[] = [];

    for (const file of files) {
      const problem =
        policy === undefined
          ? 'Could not load the upload rules. Check the connection and add the file again.'
          : policy === null
            ? 'You cannot upload files here.'
            : fileProblem(file, policy);
      const item: UploadItem = {
        ...source,
        clientKey: this.createKey(),
        fileName: file.name,
        size: file.size,
        mime: file.type,
        state: problem ? 'rejected' : 'queued',
        progress: 0,
        error: problem,
        attempts: 0,
        retryAt: null,
        mediaId: null,
        token: null,
        sha256: null,
        partSha256: null,
        header: null,
        media: null,
        persisted: false,
        dismissed: false,
        createdAt: this.now(),
      };

      if (!problem) {
        item.persisted = await this.deps.store.saveFile(item.clientKey, file);
        await this.deps.store.saveItem(item);
      }

      this.items.set(item.clientKey, item);
      added.push(item);
    }

    this.emit();
    this.deps.onQueued?.();
    this.pump();

    return added;
  }

  retry(clientKey: string): void {
    const item = this.items.get(clientKey);
    if (!item || item.state !== 'failed') {
      return;
    }

    this.update(clientKey, { state: 'queued', attempts: 0, retryAt: null, error: null });
    this.pump();
  }

  /** Stops the upload, deletes it on the server if it was started, and drops it everywhere. */
  async remove(clientKey: string): Promise<void> {
    const item = this.items.get(clientKey);
    this.running.get(clientKey)?.abort();
    this.items.delete(clientKey);
    this.emit();
    await this.deps.store.removeItem(clientKey);

    if (item?.mediaId && this.deps.cancel) {
      await this.deps.cancel(item.mediaId).catch(() => undefined);
    }
  }

  /** Drops items locally after their owner saved them; the server keeps the media. */
  async forget(clientKeys: string[]): Promise<void> {
    clientKeys.forEach((key) => this.items.delete(key));
    this.emit();
    await Promise.all(clientKeys.map((key) => this.deps.store.removeItem(key)));
  }

  /**
   * A screen's saver says why a ready file could not be saved (or `null` once it can be tried
   * again). A problem shows the tray again even if the person had hidden the row.
   */
  setSaveProblem(clientKeys: string[], problem: SaveProblem | null): void {
    clientKeys.forEach((key) => {
      if (this.items.has(key)) {
        this.update(key, problem ? { saveProblem: problem, dismissed: false } : { saveProblem: null });
      }
    });
  }

  /** Hides finished items from the tray; screens still see them. */
  dismiss(clientKeys: string[]): void {
    clientKeys.forEach((key) => {
      if (this.items.has(key)) {
        this.update(key, { dismissed: true });
      }
    });
  }

  /** Resolves once nothing is uploading (the service worker waits on this). */
  whenIdle(): Promise<void> {
    return new Promise((resolve) => {
      const check = () => {
        if (this.running.size === 0) {
          unsubscribe();
          resolve();
        }
      };
      const unsubscribe = this.subscribe(check);
      queueMicrotask(check);
    });
  }

  /** Items this context still has to finish (anything not final, except waiting for variants). */
  unfinished(): UploadItem[] {
    return this.snapshot.filter(isUploadActive);
  }

  /** Starts whatever is due. Safe to call at any time (online, visibility change, timers). */
  pump = (): void => {
    if (this.timer) {
      clearTimeout(this.timer);
      this.timer = null;
    }

    const now = this.now();
    const due = [...this.items.values()]
      .filter((item) => !this.running.has(item.clientKey))
      .filter((item) => item.state === 'queued' || item.state === 'processing')
      .filter((item) => item.retryAt === null || item.retryAt <= now)
      .filter((item) => this.deps.start !== null || (item.mediaId !== null && item.token !== null))
      .sort((a, b) => a.createdAt - b.createdAt);

    for (const item of due) {
      if (item.state === 'processing') {
        void this.pollProcessing(item.clientKey);
      } else if (this.uploadsRunning() < this.options.concurrency) {
        this.launch(item.clientKey);
      }
    }

    this.scheduleNextWake();
  };

  private launch(clientKey: string): void {
    const controller = new AbortController();
    this.running.set(clientKey, controller);
    const lock = this.deps.withLock ?? ((_name: string, task: () => Promise<void>) => task());

    void lock(`media-upload:${clientKey}`, () => this.process(clientKey, controller.signal)).finally(() => {
      this.running.delete(clientKey);
      this.pump();
      this.emit();
    });
  }

  private uploadsRunning(): number {
    return [...this.running.keys()].filter((key) => this.items.get(key)?.state !== 'processing').length;
  }

  private async process(clientKey: string, signal: AbortSignal): Promise<void> {
    let phase: 'prepare' | 'start' | 'transfer' = 'transfer';

    try {
      const file = await this.deps.store.loadFile(clientKey);
      let item = this.items.get(clientKey);
      if (!item) {
        return;
      }

      if (!file && !item.mediaId) {
        this.update(clientKey, { state: 'rejected', error: 'The file is no longer on this device. Add it again.' });
        return;
      }

      if (!item.sha256 && file) {
        if (!this.deps.start) {
          return;
        }
        phase = 'prepare';
        item = await this.prepare(clientKey, file);
      }

      phase = 'start';
      let plan = await this.plan(item, signal);
      if (!plan) {
        return;
      }
      item = this.update(clientKey, { mediaId: plan.media.id, token: plan.token, media: plan.media });

      phase = 'transfer';
      for (let round = 0; plan.media.status === 'pending' && round < 3; round++) {
        if (!file) {
          this.update(clientKey, { state: 'rejected', error: 'The file is no longer on this device. Add it again.' });
          return;
        }

        this.update(clientKey, { state: 'uploading' });
        await this.uploadParts(clientKey, plan, file, signal);
        this.update(clientKey, { state: 'completing', progress: 1 });

        try {
          const media = await this.deps.complete(plan.media.id, plan.token, signal);
          plan = { ...plan, media };
        } catch (error) {
          if (!(error instanceof UploadHttpError) || error.status !== 409) {
            throw error;
          }
          plan = await this.deps.getParts(plan.media.id, plan.token, signal);
        }
      }

      await this.settle(clientKey, plan.media);
    } catch (error) {
      if (signal.aborted || (error instanceof DOMException && error.name === 'AbortError')) {
        return;
      }

      this.handleError(clientKey, error, phase);
    }
  }

  private async prepare(clientKey: string, file: Blob): Promise<UploadItem> {
    const item = this.update(clientKey, { state: 'preparing' });
    const policies = await this.loadPolicies();
    const policy = policies.data.find((candidate) => candidate.purpose === item.purpose);
    const prepared = await this.deps.prepare(file, {
      partSize: policies.part_size,
      headerBytes: policies.header_bytes,
      maxEdge: policy?.client_max_edge ?? null,
    });

    const shrunk = prepared.file !== file;
    if (shrunk) {
      await this.deps.store.saveFile(clientKey, prepared.file);
    }

    return this.update(clientKey, {
      sha256: prepared.sha256,
      partSha256: prepared.partSha256,
      header: prepared.header,
      size: prepared.file.size,
      mime: prepared.file.type || item.mime,
      fileName: shrunk ? item.fileName.replace(/\.[^.]+$/, '') + '.jpg' : item.fileName,
    });
  }

  /** A fresh plan: start (or restart, same client key) when there is no valid token. */
  private async plan(item: UploadItem, signal: AbortSignal): Promise<MediaUploadPlan | null> {
    if (item.mediaId && item.token) {
      try {
        return await this.deps.getParts(item.mediaId, item.token, signal);
      } catch (error) {
        if (!(error instanceof UploadHttpError) || error.status !== 401) {
          throw error;
        }
      }
    }

    if (!this.deps.start) {
      return null;
    }

    if (!item.sha256 || !item.partSha256 || !item.header) {
      throw new UploadHttpError(0, 'The upload has to start again from this device.');
    }

    this.update(item.clientKey, { state: 'starting' });

    return this.deps.start({
      client_key: item.clientKey,
      purpose: item.purpose,
      filename: item.fileName,
      size: item.size,
      sha256: item.sha256,
      part_sha256: item.partSha256,
      header: item.header,
    });
  }

  private async uploadParts(clientKey: string, plan: MediaUploadPlan, file: Blob, signal: AbortSignal): Promise<void> {
    const partSize = plan.part_size;
    const sizeOf = (number: number) => Math.min(partSize, file.size - (number - 1) * partSize);
    const stored = plan.stored_parts.reduce((total, number) => total + sizeOf(number), 0);
    const sending = new Map<number, number>();
    const queue = [...plan.parts];

    const report = () => {
      const sent = [...sending.values()].reduce((total, bytes) => total + bytes, 0);
      this.update(clientKey, { progress: file.size ? Math.min(1, (stored + sent) / file.size) : 1 }, false);
    };
    report();

    const worker = async () => {
      for (let part = queue.shift(); part; part = queue.shift()) {
        const number = part.number;
        const body = file.slice((number - 1) * partSize, (number - 1) * partSize + sizeOf(number));
        await this.deps.sendPart(
          part,
          body,
          (bytes) => {
            sending.set(number, bytes);
            report();
          },
          signal,
        );
      }
    };

    await Promise.all(Array.from({ length: Math.min(this.options.partConcurrency, queue.length) }, worker));
  }

  private async settle(clientKey: string, media: Media): Promise<void> {
    if (media.status === 'rejected' || media.status === 'failed') {
      this.update(clientKey, { state: 'rejected', media, error: media.failure_reason ?? 'The file was refused.' });
      await this.deps.store.removeFile(clientKey);
      return;
    }

    if (media.status === 'pending') {
      throw new UploadHttpError(0, 'The upload did not finish.');
    }

    await this.deps.store.removeFile(clientKey);
    this.update(clientKey, {
      media,
      progress: 1,
      error: null,
      attempts: 0,
      ...(media.status === 'ready'
        ? { state: 'ready', retryAt: null }
        : { state: 'processing', retryAt: this.now() + this.options.processingPollMs }),
    });
  }

  private async pollProcessing(clientKey: string): Promise<void> {
    const item = this.items.get(clientKey);
    if (!item?.mediaId || !item.token || this.running.has(clientKey)) {
      return;
    }

    const controller = new AbortController();
    this.running.set(clientKey, controller);

    try {
      const plan = await this.deps.getParts(item.mediaId, item.token, controller.signal);
      const polls = item.attempts + 1;

      if (plan.media.status === 'uploaded' && polls < this.options.processingPolls) {
        this.update(clientKey, { media: plan.media, attempts: polls, retryAt: this.now() + this.options.processingPollMs });
      } else if (plan.media.status === 'uploaded') {
        this.update(clientKey, { media: plan.media, state: 'ready', retryAt: null });
      } else {
        await this.settle(clientKey, plan.media);
      }
    } catch {
      if (this.items.has(clientKey)) {
        this.update(clientKey, { state: 'ready', retryAt: null });
      }
    } finally {
      this.running.delete(clientKey);
      this.scheduleNextWake();
    }
  }

  private handleError(clientKey: string, error: unknown, phase: 'prepare' | 'start' | 'transfer'): void {
    const item = this.items.get(clientKey);
    if (!item) {
      return;
    }

    const message = error instanceof Error ? error.message : 'The upload failed.';

    if (phase === 'start' && error instanceof UploadHttpError && (error.status === 403 || error.status === 422)) {
      this.update(clientKey, { state: 'rejected', error: message });
      void this.deps.store.removeFile(clientKey);
      return;
    }

    if (phase === 'prepare') {
      this.update(clientKey, { state: 'rejected', error: 'This file could not be read.' });
      return;
    }

    const attempts = item.attempts + 1;

    if (attempts >= this.options.maxAttempts) {
      this.update(clientKey, { state: 'failed', attempts, error: message, retryAt: null });
      return;
    }

    this.update(clientKey, {
      state: 'queued',
      attempts,
      error: message,
      retryAt: this.now() + retryDelayMs(attempts, this.deps.random),
    });
  }

  private scheduleNextWake(): void {
    const waiting = [...this.items.values()]
      .filter((item) => !this.running.has(item.clientKey) && item.retryAt !== null && !FINAL_STATES.has(item.state))
      .map((item) => item.retryAt as number);

    if (this.timer || waiting.length === 0) {
      return;
    }

    this.timer = setTimeout(() => {
      this.timer = null;
      this.pump();
    }, Math.max(0, Math.min(...waiting) - this.now()));
  }

  private policyFor(purpose: string): Promise<MediaPolicy | null> {
    return this.loadPolicies().then((policies) => policies.data.find((policy) => policy.purpose === purpose) ?? null);
  }

  private loadPolicies(): Promise<MediaPolicies> {
    this.policies ??= this.deps.loadPolicies().catch((error) => {
      this.policies = null;
      throw error;
    });
    return this.policies;
  }

  private update(clientKey: string, patch: Partial<UploadItem>, persist = true): UploadItem {
    const current = this.items.get(clientKey);
    if (!current) {
      throw new DOMException('Upload cancelled.', 'AbortError');
    }

    const next = { ...current, ...patch };
    this.items.set(clientKey, next);
    if (persist) {
      void this.deps.store.saveItem(next);
    }
    this.emit();

    return next;
  }

  private emit(): void {
    this.snapshot = [...this.items.values()].sort((a, b) => a.createdAt - b.createdAt);
    this.listeners.forEach((listener) => listener());
  }

  private now(): number {
    return this.deps.now?.() ?? Date.now();
  }

  private createKey(): string {
    return this.deps.createKey?.() ?? crypto.randomUUID();
  }
}

export function isUploadActive(item: UploadItem): boolean {
  return !FINAL_STATES.has(item.state) && item.state !== 'processing';
}

/**
 * Uploaded and verified, but no screen has saved it yet. Such a file is not done: the server
 * deletes media that nothing claims within a day. A saver lets go of it with `forget` once the
 * owner holds it; files nothing will save say `finishedWhenReady`.
 */
export function isAwaitingSave(item: UploadItem): boolean {
  return item.state === 'ready' && !item.finishedWhenReady;
}

/** Media ids a screen can send with its save: uploaded and verified, variants optional. */
export function savableMediaIds(items: UploadItem[]): string[] {
  return items
    .filter((item) => item.mediaId && (item.state === 'ready' || item.state === 'processing'))
    .map((item) => item.mediaId as string);
}

function fileProblem(file: File, policy: MediaPolicy): string | null {
  const extension = file.name.split('.').pop()?.toLowerCase() ?? '';

  if (!policy.extensions.includes(extension)) {
    return `Only ${policy.extensions.map((ext) => ext.toUpperCase()).join(', ')} files can be uploaded here.`;
  }

  if (file.size === 0) {
    return 'The file is empty.';
  }

  if (file.size > policy.max_bytes && !policy.client_max_edge) {
    return `The file must be ${Math.round(policy.max_bytes / 1024 / 1024)} MB or smaller.`;
  }

  return null;
}
