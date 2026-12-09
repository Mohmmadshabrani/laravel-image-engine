import {
  createContext,
  createElement,
  type ReactNode,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useState,
  useSyncExternalStore,
} from 'react';
import { registerMediaUploadWorker } from './background';
import { createPageUploadEngine } from './page';
import type { SaveProblem, UploadItem } from './types';
import { isUploadActive, type MediaUploadEngine, savableMediaIds } from './upload-engine';

const MediaUploadContext = createContext<MediaUploadEngine | null>(null);

export type MediaUploadProviderProps = {
  children: ReactNode;
  /** Defaults to `createPageUploadEngine()`. */
  engine?: MediaUploadEngine;
  /** URL of your service worker file, to finish uploads in the background. Leave it out to skip that. */
  workerUrl?: string | null;
};

/** One queue for the whole app, so uploads keep going while people move between pages. */
export function MediaUploadProvider({ children, engine, workerUrl = null }: MediaUploadProviderProps) {
  const [instance] = useState(() => engine ?? createPageUploadEngine());

  useEffect(() => {
    void instance.restore();
    if (workerUrl) {
      void registerMediaUploadWorker(workerUrl);
    }

    const wake = () => instance.pump();
    window.addEventListener('online', wake);
    document.addEventListener('visibilitychange', wake);

    return () => {
      window.removeEventListener('online', wake);
      document.removeEventListener('visibilitychange', wake);
    };
  }, [instance, workerUrl]);

  return createElement(MediaUploadContext.Provider, { value: instance }, children);
}

function useEngine(): MediaUploadEngine {
  const engine = useContext(MediaUploadContext);
  if (!engine) {
    throw new Error('useMediaUploads needs a MediaUploadProvider above it.');
  }
  return engine;
}

/** Every item in the queue, for an upload tray. */
export function useMediaUploadQueue() {
  const engine = useEngine();
  const items = useSyncExternalStore(engine.subscribe, engine.getSnapshot);

  return {
    items,
    retry: useCallback((clientKey: string) => engine.retry(clientKey), [engine]),
    remove: useCallback((clientKey: string) => engine.remove(clientKey), [engine]),
    dismiss: useCallback((clientKeys: string[]) => engine.dismiss(clientKeys), [engine]),
    /** Lets go of exactly these items after their owner saved them; the files stay on the server. */
    forget: useCallback((clientKeys: string[]) => engine.forget(clientKeys), [engine]),
    /** For a saver that works for the whole app: say why a ready file could not be saved, or `null` to try it again. */
    setSaveProblem: useCallback(
      (clientKeys: string[], problem: SaveProblem | null) => engine.setSaveProblem(clientKeys, problem),
      [engine],
    ),
  };
}

export type UseMediaUploadsOptions = {
  purpose: string;
  /** Stable key of the form or record, so the screen finds its files again after a reload. */
  scope: string;
  /** Where the files come from, shown in the tray ("Ticket #482"). */
  label: string;
  href?: string;
  /** Nothing will ever save these files: the tray calls them done when ready. */
  finishedWhenReady?: boolean;
};

/**
 * A screen's own uploads: add files, then send `readyIds` with the save and `forgetSaved` after it.
 * A ready file that is still here is awaiting its save (`isAwaitingSave`).
 */
export function useMediaUploads({ purpose, scope, label, href, finishedWhenReady }: UseMediaUploadsOptions) {
  const engine = useEngine();
  const all = useSyncExternalStore(engine.subscribe, engine.getSnapshot);
  const items = useMemo(
    () => all.filter((item) => item.purpose === purpose && item.scope === scope),
    [all, purpose, scope],
  );

  return {
    items,
    readyIds: useMemo(() => savableMediaIds(items), [items]),
    pendingCount: useMemo(() => items.filter(isUploadActive).length, [items]),
    add: useCallback(
      (files: File[]): Promise<UploadItem[]> =>
        engine.add(files, { purpose, scope, label, href, finishedWhenReady }),
      [engine, purpose, scope, label, href, finishedWhenReady],
    ),
    retry: useCallback((clientKey: string) => engine.retry(clientKey), [engine]),
    remove: useCallback((clientKey: string) => engine.remove(clientKey), [engine]),
    /** Pass `null` to clear a save problem so the saver tries those files again. */
    setSaveProblem: useCallback(
      (clientKeys: string[], problem: SaveProblem | null) => engine.setSaveProblem(clientKeys, problem),
      [engine],
    ),
    /**
     * Call after the owner saved: the files stay on the server, the queue lets go of them. With no
     * argument it lets go of every ready item of this screen; pass the `clientKey`s that were sent
     * when more files may have finished while the save ran, so those are not dropped unsaved.
     */
    forgetSaved: useCallback(
      (clientKeys?: string[]) =>
        engine.forget(
          clientKeys ??
            items
              .filter((item) => item.state === 'ready' || item.state === 'processing')
              .map((item) => item.clientKey),
        ),
      [engine, items],
    ),
  };
}
