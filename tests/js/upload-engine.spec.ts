import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createMemoryMediaUploadStore } from '../../resources/js/media-store';
import { UploadHttpError } from '../../resources/js/transfer';
import type { Media, MediaPolicies, MediaUploadPlan, UploadItem } from '../../resources/js/types';
import {
  isAwaitingSave,
  MediaUploadEngine,
  retryDelayMs,
  savableMediaIds,
  type UploadEngineDeps,
} from '../../resources/js/upload-engine';

const PART = 4;

const policies: MediaPolicies = {
  data: [
    {
      purpose: 'test',
      mimes: ['image/jpeg'],
      extensions: ['jpg', 'jpeg'],
      max_bytes: 100,
      max_per_owner: 20,
      client_max_edge: null,
    },
  ],
  part_size: PART,
  header_bytes: 4,
};

function media(status: Media['status'], extra: Partial<Media> = {}): Media {
  return {
    id: 'media-1',
    purpose: 'test',
    status,
    failure_reason: null,
    original_name: 'car.jpg',
    mime: 'image/jpeg',
    size: 10,
    width: null,
    height: null,
    url: null,
    variants: {},
    created_at: null,
    ...extra,
  };
}

function plan(status: Media['status'], missing: number[], stored: number[] = []): MediaUploadPlan {
  return {
    media: media(status),
    token: 'token-1',
    part_size: PART,
    stored_parts: stored,
    parts: missing.map((number) => ({ number, url: `https://s3.test/${number}`, headers: {} })),
  };
}

function setup(overrides: Partial<UploadEngineDeps> = {}) {
  const store = createMemoryMediaUploadStore();
  const deps = {
    store,
    loadPolicies: vi.fn(async () => policies),
    start: vi.fn(async () => plan('pending', [1, 2, 3])),
    cancel: vi.fn(async () => undefined),
    getParts: vi.fn(async () => plan('ready', [], [1, 2, 3])),
    complete: vi.fn(async () => media('ready')),
    sendPart: async (_part, body, onProgress) => onProgress(body.size),
    prepare: vi.fn(async (file: Blob) => ({
      file,
      sha256: 'a'.repeat(64),
      partSha256: ['b', 'c', 'd'],
      header: 'aGVhZA==',
    })),
    random: () => 0,
    createKey: () => 'key-1',
    ...overrides,
  } satisfies UploadEngineDeps;

  const sent: number[][] = [];
  const recorded: UploadEngineDeps = {
    ...deps,
    sendPart: (part, body, onProgress, signal) => {
      sent.push([part.number, body.size]);
      return deps.sendPart(part, body, onProgress, signal);
    },
  };

  return { deps, store, sent, engine: new MediaUploadEngine(recorded, { processingPollMs: 100 }) };
}

const photo = () => new File(['0123456789'], 'car.jpg', { type: 'image/jpeg' });
const only = (engine: MediaUploadEngine): UploadItem => engine.getSnapshot()[0];

describe('MediaUploadEngine', () => {
  beforeEach(() => {
    vi.useFakeTimers();
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  it('prepares, starts, sends every part and completes to ready', async () => {
    const { engine, deps, sent } = setup();

    await engine.add([photo()], { purpose: 'test', scope: 'lab', label: 'Lab' });

    await vi.waitFor(() => expect(only(engine).state).toBe('ready'));
    expect(deps.start).toHaveBeenCalledWith(expect.objectContaining({ client_key: 'key-1', size: 10, part_sha256: ['b', 'c', 'd'] }));
    expect(sent).toEqual([
      [1, 4],
      [2, 4],
      [3, 2],
    ]);
    expect(only(engine).progress).toBe(1);
    expect(savableMediaIds(engine.getSnapshot())).toEqual(['media-1']);
  });

  it('refuses a file the purpose does not take without calling the server', async () => {
    const { engine, deps } = setup();

    await engine.add([new File(['x'], 'notes.txt')], { purpose: 'test', scope: 'lab', label: 'Lab' });

    expect(only(engine).state).toBe('rejected');
    expect(only(engine).error).toBe('Only JPG, JPEG files can be uploaded here.');
    expect(deps.start).not.toHaveBeenCalled();
  });

  it('shows the server reason when the start is refused', async () => {
    const { engine } = setup({
      start: vi.fn(async () => {
        throw new UploadHttpError(422, 'The file content is not a valid JPG file.');
      }),
    });

    await engine.add([photo()], { purpose: 'test', scope: 'lab', label: 'Lab' });

    await vi.waitFor(() => expect(only(engine).state).toBe('rejected'));
    expect(only(engine).error).toBe('The file content is not a valid JPG file.');
  });

  it('retries a dropped part after a growing wait and then finishes', async () => {
    let calls = 0;
    const { engine, deps } = setup({
      sendPart: vi.fn(async (_part, body: Blob, onProgress: (bytes: number) => void) => {
        calls++;
        if (calls === 2) {
          throw new UploadHttpError(0, 'The connection dropped.');
        }
        onProgress(body.size);
      }),
      getParts: vi.fn(async () => plan('pending', [2, 3], [1])),
    });

    await engine.add([photo()], { purpose: 'test', scope: 'lab', label: 'Lab' });

    await vi.waitFor(() => expect(only(engine).error).toBe('The connection dropped.'));
    expect(only(engine).state).toBe('queued');
    expect(only(engine).retryAt).not.toBeNull();

    await vi.advanceTimersByTimeAsync(retryDelayMs(1, () => 0));

    await vi.waitFor(() => expect(only(engine).state).toBe('ready'));
    expect(deps.getParts).toHaveBeenCalledWith('media-1', 'token-1', expect.anything());
  });

  it('gives up after the last attempt and starts again on retry', async () => {
    let failing = true;
    const { engine } = setup({
      sendPart: vi.fn(async (_part, body: Blob, onProgress: (bytes: number) => void) => {
        if (failing) {
          throw new UploadHttpError(503, 'Service unavailable.');
        }
        onProgress(body.size);
      }),
      getParts: vi.fn(async () => plan('pending', [1, 2, 3])),
    });

    await engine.add([photo()], { purpose: 'test', scope: 'lab', label: 'Lab' });
    await vi.advanceTimersByTimeAsync(120_000);

    expect(only(engine).state).toBe('failed');
    expect(only(engine).attempts).toBe(6);

    failing = false;
    engine.retry('key-1');

    await vi.waitFor(() => expect(only(engine).state).toBe('ready'));
  });

  it('sends the parts complete reports missing, then completes', async () => {
    const complete = vi
      .fn()
      .mockRejectedValueOnce(new UploadHttpError(409, 'Some parts have not been uploaded yet.'))
      .mockResolvedValueOnce(media('ready'));
    const { engine, sent } = setup({ complete, getParts: vi.fn(async () => plan('pending', [3], [1, 2])) });

    await engine.add([photo()], { purpose: 'test', scope: 'lab', label: 'Lab' });

    await vi.waitFor(() => expect(only(engine).state).toBe('ready'));
    expect(sent.map(([number]) => number)).toEqual([1, 2, 3, 3]);
  });

  it('resumes an upload a previous page left half done', async () => {
    const { engine, deps, store, sent } = setup({ getParts: vi.fn(async () => plan('pending', [3], [1, 2])) });
    await store.saveFile('key-1', photo());
    await store.saveItem({
      ...stored(),
      state: 'uploading',
      mediaId: 'media-1',
      token: 'token-1',
      sha256: 'a'.repeat(64),
      partSha256: ['b', 'c', 'd'],
      header: 'aGVhZA==',
    });

    await engine.restore();

    await vi.waitFor(() => expect(only(engine).state).toBe('ready'));
    expect(deps.start).not.toHaveBeenCalled();
    expect(sent.map(([number]) => number)).toEqual([3]);
  });

  it('waits for the variants, then marks the file ready', async () => {
    const getParts = vi
      .fn()
      .mockResolvedValueOnce(plan('uploaded', [], [1, 2, 3]))
      .mockResolvedValueOnce(plan('ready', [], [1, 2, 3]));
    const { engine } = setup({ complete: vi.fn(async () => media('uploaded')), getParts });

    await engine.add([photo()], { purpose: 'test', scope: 'lab', label: 'Lab' });

    await vi.waitFor(() => expect(only(engine).state).toBe('processing'));
    expect(savableMediaIds(engine.getSnapshot())).toEqual(['media-1']);

    await vi.advanceTimersByTimeAsync(250);
    await vi.waitFor(() => expect(only(engine).state).toBe('ready'));
  });

  it('cancels a started upload on the server when it is removed', async () => {
    const { engine, deps, store } = setup({ complete: vi.fn(() => new Promise<Media>(() => undefined)) });

    await engine.add([photo()], { purpose: 'test', scope: 'lab', label: 'Lab' });
    await vi.waitFor(() => expect(only(engine).state).toBe('completing'));

    await engine.remove('key-1');

    expect(engine.getSnapshot()).toEqual([]);
    expect(deps.cancel).toHaveBeenCalledWith('media-1');
    expect(await store.loadItems()).toEqual([]);
  });

  it('leaves uploads that never started to the page when it runs without a session', async () => {
    const { engine, store, sent } = setup({ start: null });
    await store.saveFile('key-1', photo());
    await store.saveItem(stored());

    await engine.restore();
    await engine.whenIdle();

    expect(only(engine).state).toBe('queued');
    expect(sent).toEqual([]);
  });
});

describe('a file that is ready but not saved yet', () => {
  beforeEach(() => {
    vi.useFakeTimers();
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  function twoKeys() {
    let next = 0;
    return () => `key-${++next}`;
  }

  async function readyPair() {
    const made = setup({ createKey: twoKeys() });
    await made.engine.add([photo(), photo()], { purpose: 'test', scope: 'lab', label: 'Lab' });
    await vi.waitFor(() => expect(made.engine.getSnapshot().map((item) => item.state)).toEqual(['ready', 'ready']));
    return made;
  }

  it('stays in the queue, awaiting its save, until the screen forgets it', async () => {
    const { engine } = await readyPair();

    expect(engine.getSnapshot().map(isAwaitingSave)).toEqual([true, true]);
    expect(savableMediaIds(engine.getSnapshot())).toHaveLength(2);
  });

  it('is done as soon as it is ready when the screen says nothing will save it', async () => {
    const { engine } = setup();

    await engine.add([photo()], { purpose: 'test', scope: 'lab', label: 'Lab', finishedWhenReady: true });
    await vi.waitFor(() => expect(only(engine).state).toBe('ready'));

    expect(only(engine).finishedWhenReady).toBe(true);
    expect(isAwaitingSave(only(engine))).toBe(false);
  });

  it('lets go of exactly the keys it is given, in memory and on the device', async () => {
    const { engine, store } = await readyPair();

    await engine.forget(['key-1']);

    expect(engine.getSnapshot().map((item) => item.clientKey)).toEqual(['key-2']);
    expect((await store.loadItems()).map((item) => item.clientKey)).toEqual(['key-2']);
    await engine.forget(['key-1', 'unknown']);
    expect(engine.getSnapshot()).toHaveLength(1);
  });

  it('keeps a save problem on the file, shows a hidden row again, and clears it for a new try', async () => {
    const { engine, store } = await readyPair();
    engine.dismiss(['key-1']);

    engine.setSaveProblem(['key-1', 'unknown'], { kind: 'refused', message: 'car.jpg: A file could not be read.' });

    const [first, second] = engine.getSnapshot();
    expect(first.saveProblem).toEqual({ kind: 'refused', message: 'car.jpg: A file could not be read.' });
    expect(first.dismissed).toBe(false);
    expect(second.saveProblem ?? null).toBeNull();
    expect((await store.loadItems()).find((item) => item.clientKey === 'key-1')?.saveProblem?.kind).toBe('refused');

    engine.setSaveProblem(['key-1'], null);
    expect(engine.getSnapshot()[0].saveProblem).toBeNull();
  });
});

describe('retryDelayMs', () => {
  it('doubles from one second up to thirty, plus jitter', () => {
    expect([1, 2, 3, 6, 9].map((attempt) => retryDelayMs(attempt, () => 0))).toEqual([1000, 2000, 4000, 30_000, 30_000]);
    expect(retryDelayMs(1, () => 0.5)).toBe(1500);
  });
});

function stored(): UploadItem {
  return {
    purpose: 'test',
    scope: 'lab',
    label: 'Lab',
    clientKey: 'key-1',
    fileName: 'car.jpg',
    size: 10,
    mime: 'image/jpeg',
    state: 'queued',
    progress: 0,
    error: null,
    attempts: 0,
    retryAt: null,
    mediaId: null,
    token: null,
    sha256: null,
    partSha256: null,
    header: null,
    media: null,
    persisted: true,
    dismissed: false,
    createdAt: Date.now(),
  };
}
