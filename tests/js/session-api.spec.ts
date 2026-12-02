import { afterEach, describe, expect, it, vi } from 'vitest';
import { createSessionApi } from '../../resources/js/session-api';
import { UploadHttpError } from '../../resources/js/transfer';

function answer(status: number, body: unknown): void {
  vi.stubGlobal(
    'fetch',
    vi.fn(async () => new Response(body === null ? null : JSON.stringify(body), { status })),
  );
}

describe('createSessionApi', () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('posts the start payload to the base URL and returns the plan', async () => {
    answer(201, { token: 't' });

    const plan = await createSessionApi('/uploads').start({
      client_key: 'k',
      purpose: 'test',
      filename: 'car.jpg',
      size: 1,
      sha256: 'a',
      part_sha256: ['a'],
      header: 'aA==',
    });

    expect(plan).toEqual({ token: 't' });
    expect(fetch).toHaveBeenCalledWith(
      '/uploads',
      expect.objectContaining({ method: 'POST', credentials: 'same-origin', body: expect.stringContaining('"client_key":"k"') }),
    );
  });

  it('turns a refusal into an UploadHttpError carrying the first validation message', async () => {
    answer(422, { message: 'The given data was invalid.', errors: { size: ['The file must be 25 MB or smaller.'] } });

    const error = await createSessionApi()
      .loadPolicies()
      .catch((caught: unknown) => caught);

    expect(error).toBeInstanceOf(UploadHttpError);
    expect((error as UploadHttpError).status).toBe(422);
    expect((error as UploadHttpError).message).toBe('The file must be 25 MB or smaller.');
  });

  it('cancels with a DELETE and accepts an empty answer', async () => {
    answer(204, null);

    await expect(createSessionApi().cancel('01ABC')).resolves.toBeUndefined();
    expect(fetch).toHaveBeenCalledWith('/api/media/01ABC', expect.objectContaining({ method: 'DELETE' }));
  });
});
