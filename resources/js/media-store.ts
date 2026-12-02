import type { UploadItem } from './types';

/** Where the queue keeps items and their bytes between page loads (and for the service worker). */
export type MediaUploadStore = {
  loadItems(): Promise<UploadItem[]>;
  saveItem(item: UploadItem): Promise<void>;
  /** Resolves `false` when the bytes could only be kept in memory (no IndexedDB, quota full). */
  saveFile(clientKey: string, file: Blob): Promise<boolean>;
  loadFile(clientKey: string): Promise<Blob | null>;
  removeFile(clientKey: string): Promise<void>;
  removeItem(clientKey: string): Promise<void>;
};

export const DEFAULT_DATABASE_NAME = 'image-engine-uploads';
const ITEMS = 'items';
const FILES = 'files';

export function createMemoryMediaUploadStore(): MediaUploadStore {
  const items = new Map<string, UploadItem>();
  const files = new Map<string, Blob>();

  return {
    loadItems: async () => [...items.values()],
    saveItem: async (item) => {
      items.set(item.clientKey, item);
    },
    saveFile: async (clientKey, file) => {
      files.set(clientKey, file);
      return false;
    },
    loadFile: async (clientKey) => files.get(clientKey) ?? null,
    removeFile: async (clientKey) => {
      files.delete(clientKey);
    },
    removeItem: async (clientKey) => {
      items.delete(clientKey);
      files.delete(clientKey);
    },
  };
}

/** IndexedDB store, with an in-memory copy for anything IndexedDB refuses. */
export function createMediaUploadStore(databaseName = DEFAULT_DATABASE_NAME): MediaUploadStore {
  const memory = createMemoryMediaUploadStore();

  if (typeof indexedDB === 'undefined') {
    return memory;
  }

  const database = openDatabase(databaseName).catch(() => null);

  const run = async <T>(
    store: string,
    mode: IDBTransactionMode,
    action: (objects: IDBObjectStore) => IDBRequest<T>,
  ): Promise<T | null> => {
    const db = await database;
    if (!db) {
      return null;
    }

    return new Promise<T>((resolve, reject) => {
      const transaction = db.transaction(store, mode);
      const request = action(transaction.objectStore(store));
      transaction.oncomplete = () => resolve(request.result);
      transaction.onerror = () => reject(transaction.error);
      transaction.onabort = () => reject(transaction.error);
    });
  };

  return {
    loadItems: async () => {
      const stored = await run<UploadItem[]>(ITEMS, 'readonly', (objects) => objects.getAll()).catch(() => null);
      const inMemory = await memory.loadItems();
      const keys = new Set(inMemory.map((item) => item.clientKey));
      return [...inMemory, ...(stored ?? []).filter((item) => !keys.has(item.clientKey))];
    },
    saveItem: async (item) => {
      const saved = await run(ITEMS, 'readwrite', (objects) => objects.put(item, item.clientKey)).catch(() => null);
      if (saved === null) {
        await memory.saveItem(item);
      }
    },
    saveFile: async (clientKey, file) => {
      const saved = await run(FILES, 'readwrite', (objects) => objects.put(file, clientKey)).catch(() => null);
      if (saved === null) {
        await memory.saveFile(clientKey, file);
        return false;
      }
      return true;
    },
    loadFile: async (clientKey) => {
      const inMemory = await memory.loadFile(clientKey);
      if (inMemory) {
        return inMemory;
      }
      const stored = await run<Blob | undefined>(FILES, 'readonly', (objects) => objects.get(clientKey)).catch(() => null);
      return stored ?? null;
    },
    removeFile: async (clientKey) => {
      await memory.removeFile(clientKey);
      await run(FILES, 'readwrite', (objects) => objects.delete(clientKey)).catch(() => null);
    },
    removeItem: async (clientKey) => {
      await memory.removeItem(clientKey);
      await run(ITEMS, 'readwrite', (objects) => objects.delete(clientKey)).catch(() => null);
      await run(FILES, 'readwrite', (objects) => objects.delete(clientKey)).catch(() => null);
    },
  };
}

function openDatabase(name: string): Promise<IDBDatabase> {
  return new Promise((resolve, reject) => {
    const request = indexedDB.open(name, 1);
    request.onupgradeneeded = () => {
      request.result.createObjectStore(ITEMS);
      request.result.createObjectStore(FILES);
    };
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error);
  });
}
