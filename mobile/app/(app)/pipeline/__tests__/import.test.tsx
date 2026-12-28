import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import type { ReactNode } from 'react';

import importFixture from '@/api/__fixtures__/import.json';
import searchesFixture from '@/api/__fixtures__/searches.json';
import * as client from '@/api/client';
import { queryKeys } from '@/api/queryKeys';
import ImportDetail from '../[id]';

jest.mock('expo-router', () => ({
  Link: ({ children }: { children: ReactNode }) => children,
  useLocalSearchParams: () => ({ id: '1' }),
}));

let queryClient: QueryClient;

const renderScreen = () =>
  render(
    <QueryClientProvider client={queryClient}>
      <ImportDetail />
    </QueryClientProvider>,
  );

const mockServer = (importResponse: () => Promise<unknown>, runChunk = async (): Promise<unknown> => ({})) =>
  jest.spyOn(client, 'apiRequest').mockImplementation(async (path: string) => {
    if (path === '/imports/1') return importResponse();
    if (path === '/searches/run-chunk') return runChunk();
    return searchesFixture;
  });

const importWith = (status: string) => async () => ({ data: { ...importFixture.data, status } });

beforeEach(() => {
  jest.restoreAllMocks();
  queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false, gcTime: 0 }, mutations: { gcTime: 0 } },
  });
});

afterEach(() => queryClient.clear());

describe('<ImportDetail />', () => {
  it('counts progress from the coverage and offers to run a paused import', async () => {
    mockServer(importWith('paused'));
    renderScreen();

    await waitFor(() => expect(screen.getByText('Paused · 1 of 2')).toBeTruthy());
    expect(screen.getByLabelText('Run in the background')).toBeTruthy();
  });

  it('offers no run for a cancelled import', async () => {
    mockServer(importWith('cancelled'));
    renderScreen();

    await waitFor(() => expect(screen.getByText('Cancelled · 1 of 2 ran')).toBeTruthy());
    expect(screen.queryByLabelText('Run in the background')).toBeNull();
  });

  it('says why a run could not start', async () => {
    mockServer(importWith('paused'), () => Promise.reject(new client.ApiError(429, 'Too Many Attempts.')));
    renderScreen();

    await waitFor(() => screen.getByLabelText('Run in the background'));
    fireEvent.press(screen.getByLabelText('Run in the background'));

    await waitFor(() => expect(screen.getByText('Too Many Attempts.')).toBeTruthy());
  });

  it('keeps the screen when one poll fails', async () => {
    // Polling every 5 seconds makes a dropped request ordinary. It must not
    // replace a loaded screen with an error.
    let online = true;
    mockServer(() =>
      online ? importWith('running')() : Promise.reject(new Error('Network request failed')),
    );
    renderScreen();
    await waitFor(() => screen.getByText('Running in the background · 1 of 2'));

    online = false;
    await act(async () => {
      await queryClient.refetchQueries({ queryKey: queryKeys.import(1) });
      // React Query tells the screen on a timer of its own.
      await new Promise((resolve) => setTimeout(resolve, 10));
    });

    expect(queryClient.getQueryState(queryKeys.import(1))?.status).toBe('error');
    expect(screen.getByText('Running in the background · 1 of 2')).toBeTruthy();
  });
});
