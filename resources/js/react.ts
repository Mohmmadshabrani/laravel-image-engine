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
import type { UploadItem } from './types';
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
  };
}

export type UseMediaUploadsOptions = {
  purpose: string;
  /** Stable key of the form or record, so the screen finds its files again after a reload. */
  scope: string;
  /** Where the files come from, shown in the tray ("Ticket #482"). */
  label: string;
  href?: string;
};

/** A screen's own uploads: add files, then send `readyIds` with the save. */
export function useMediaUploads({ purpose, scope, label, href }: UseMediaUploadsOptions) {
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
      (files: File[]): Promise<UploadItem[]> => engine.add(files, { purpose, scope, label, href }),
      [engine, purpose, scope, label, href],
    ),
    retry: useCallback((clientKey: string) => engine.retry(clientKey), [engine]),
    remove: useCallback((clientKey: string) => engine.remove(clientKey), [engine]),
    /** Call after the owner saved: the files stay on the server, the queue lets go of them. */
    forgetSaved: useCallback(
      () =>
        engine.forget(
          items.filter((item) => item.state === 'ready' || item.state === 'processing').map((item) => item.clientKey),
        ),
      [engine, items],
    ),
  };
}
