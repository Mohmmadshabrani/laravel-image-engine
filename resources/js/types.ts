/** @see src/Enums/MediaStatus.php */
export type MediaStatus = 'pending' | 'uploaded' | 'ready' | 'rejected' | 'failed';

export type MediaVariantUrl = {
  url: string;
  width: number;
  height: number;
};

/** @see src/Resources/MediaResource.php */
export type Media = {
  id: string;
  purpose: string;
  status: MediaStatus;
  failure_reason: string | null;
  original_name: string;
  mime: string;
  size: number;
  width: number | null;
  height: number | null;
  url: string | null;
  variants: Record<string, MediaVariantUrl>;
  created_at: string | null;
};

export type MediaPartUrl = {
  number: number;
  url: string;
  headers: Record<string, string>;
};

/** @see src/Resources/MediaUploadPlanResource.php */
export type MediaUploadPlan = {
  media: Media;
  token: string;
  part_size: number;
  stored_parts: number[];
  parts: MediaPartUrl[];
};

/** @see src/Queries/GetMediaPolicies.php */
export type MediaPolicy = {
  purpose: string;
  mimes: string[];
  extensions: string[];
  max_bytes: number;
  max_per_owner: number;
  client_max_edge: number | null;
};

export type MediaPolicies = {
  data: MediaPolicy[];
  part_size: number;
  header_bytes: number;
};

/** Payload of the start call (`StartMediaUploadRequest`). */
export type StartMediaUploadPayload = {
  client_key: string;
  purpose: string;
  filename: string;
  size: number;
  sha256: string;
  part_sha256: string[];
  header: string;
};

export type UploadState =
  | 'queued'
  | 'preparing'
  | 'starting'
  | 'uploading'
  | 'completing'
  | 'processing'
  | 'ready'
  | 'failed'
  | 'rejected';

/** Where a file came from, shown in the upload tray. */
export type UploadSource = {
  purpose: string;
  scope: string;
  label: string;
  href?: string;
  /**
   * An upload is done only when a screen has saved it (`forget`). Set this for files nothing will
   * ever save (the dev Media lab), so the tray calls them done as soon as they are ready.
   */
  finishedWhenReady?: boolean;
};

/**
 * Why a file that finished uploading could not be saved by its screen. `waiting`: the save will be
 * tried again by itself (no connection). `refused`: the server refused this file. `failed`: the
 * save failed for another reason. The last two wait for the person (Remove, or try again).
 */
export type SaveProblem = {
  kind: 'waiting' | 'refused' | 'failed';
  message: string;
};

/** One file in the queue. Everything here is plain data so it can live in IndexedDB. */
export type UploadItem = UploadSource & {
  clientKey: string;
  fileName: string;
  size: number;
  mime: string;
  state: UploadState;
  progress: number;
  error: string | null;
  attempts: number;
  retryAt: number | null;
  mediaId: string | null;
  token: string | null;
  sha256: string | null;
  partSha256: string[] | null;
  header: string | null;
  media: Media | null;
  persisted: boolean;
  /** Hidden from the upload tray; screens still see it. */
  dismissed: boolean;
  createdAt: number;
  /** Set by the screen's saver when a ready file could not be saved; absent on files saved fine. */
  saveProblem?: SaveProblem | null;
};
