/** @jest-environment jsdom */
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, renderHook, waitFor } from '@testing-library/react-native';
import type { ReactNode } from 'react';

import * as client from '@/api/client';
import { canStartRun, useBulkRun } from '../useBulkRun';

const newQueryClient = () =>
  new QueryClient({
    defaultOptions: { queries: { retry: false, gcTime: 0 }, mutations: { gcTime: 0 } },
  });

const renderRun = (queryClient = newQueryClient()) =>
  renderHook(() => useBulkRun(12), {
    wrapper: ({ children }: { children: ReactNode }) => (
      <QueryClientProvider client={queryClient}>{children}</QueryClientProvider>
    ),
  });

/** Each GET takes the next status and repeats the last; the POST is separate. */
const mockServer = (statuses: string[], runChunk: () => Promise<unknown> = async () => ({})) => {
  const remaining = [...statuses];

  return jest.spyOn(client, 'apiRequest').mockImplementation(async (path: string) => {
    if (path === '/searches/run-chunk') return runChunk();

    const status = remaining.length > 1 ? remaining.shift() : remaining[0];
    return { data: { id: 12, status } };
  });
};

const callsTo = (spy: jest.SpyInstance, path: string) =>
  spy.mock.calls.filter(([called]) => called === path).length;

describe('useBulkRun', () => {
  beforeEach(() => jest.restoreAllMocks());
  afterEach(() => jest.useRealTimers());

  it('asks the server once and does not loop', async () => {
    const spy = mockServer(['paused', 'queued']);
    const { result } = renderRun();
    await waitFor(() => expect(result.current.status).toBe('paused'));

    await act(() => result.current.start());

    await waitFor(() => expect(result.current.status).toBe('queued'));
    expect(result.current.isStarting).toBe(false);
    expect(callsTo(spy, '/searches/run-chunk')).toBe(1);
    expect(spy).toHaveBeenCalledWith(
      '/searches/run-chunk',
      expect.objectContaining({ method: 'POST', body: { csv_import_id: 12 } }),
    );
  });

  it('polls the import every 5 seconds while it is running', async () => {
    jest.useFakeTimers();
    const spy = mockServer(['running', 'finished']);
    const queryClient = newQueryClient();
    const invalidate = jest.spyOn(queryClient, 'invalidateQueries');
    const { result } = renderRun(queryClient);
    await act(() => jest.advanceTimersByTimeAsync(0));
    expect(result.current.status).toBe('running');

    await act(() => jest.advanceTimersByTimeAsync(5000));
    expect(callsTo(spy, '/imports/12')).toBe(2);

    // React Query hands results over on a timer of its own.
    await act(() => jest.advanceTimersByTimeAsync(1));
    expect(result.current.status).toBe('finished');
    // The query rows below the panel have changed too.
    expect(invalidate).toHaveBeenCalledWith({ queryKey: ['searches'] });

    await act(() => jest.advanceTimersByTimeAsync(10000));
    expect(callsTo(spy, '/imports/12')).toBe(2);
  });

  it('reports a cancelled import', async () => {
    const message = 'This import was cancelled, so it can no longer run.';
    mockServer(['paused', 'cancelled'], () => Promise.reject(new client.ApiError(409, message)));
    const { result } = renderRun();
    await waitFor(() => expect(result.current.status).toBe('paused'));

    await act(() => result.current.start());

    expect(result.current.error).toBe(message);
    await waitFor(() => expect(result.current.status).toBe('cancelled'));
  });

  it('reports a start that never reached the server', async () => {
    mockServer(['paused'], () => Promise.reject(new Error('Network request failed')));
    const { result } = renderRun();
    await waitFor(() => expect(result.current.status).toBe('paused'));

    await act(() => result.current.start());

    expect(result.current.error).toBe('Network request failed');
    expect(result.current.isStarting).toBe(false);
  });

  it('is idle until the import loads', () => {
    jest.spyOn(client, 'apiRequest').mockReturnValue(new Promise(() => {}));

    expect(renderRun().result.current.status).toBe('idle');
  });

  it('offers a start only when there is work and nothing is running', () => {
    expect(canStartRun('idle', 3)).toBe(true);
    expect(canStartRun('paused', 3)).toBe(true);
    expect(canStartRun('finished', 3)).toBe(true);
    expect(canStartRun('queued', 3)).toBe(false);
    expect(canStartRun('running', 3)).toBe(false);
    expect(canStartRun('cancelled', 3)).toBe(false);
    expect(canStartRun('finished', 0)).toBe(false);
  });
});
