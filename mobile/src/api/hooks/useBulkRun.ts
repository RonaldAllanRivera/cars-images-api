import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useCallback, useEffect, useRef, useState } from 'react';

import { apiRequest } from '../client';
import { queryKeys } from '../queryKeys';
import { RunChunkResponseSchema } from '../schemas';
import type { ImportStatus } from '../schemas';
import { fetchImport } from './useImports';

export type RunStatus = 'idle' | ImportStatus;

const POLL_MS = 5000;

const isActive = (status: ImportStatus | undefined) => status === 'queued' || status === 'running';

export function canStartRun(status: RunStatus, notRun: number): boolean {
  return notRun > 0 && (status === 'idle' || status === 'paused' || status === 'finished');
}

/**
 * Asks the server to run an import, then watches it.
 *
 * The server does the work, so the import's own status is the only run state
 * and closing the app changes nothing. Shares its query with useImport, so
 * each poll refreshes the coverage counts as well.
 */
export function useBulkRun(csvImportId: number) {
  const queryClient = useQueryClient();
  const [isStarting, setIsStarting] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const { data } = useQuery({
    queryKey: queryKeys.import(csvImportId),
    queryFn: () => fetchImport(csvImportId),
    refetchInterval: (query) => (isActive(query.state.data?.status) ? POLL_MS : false),
  });

  const status: RunStatus = data?.status ?? 'idle';

  const previous = useRef<RunStatus>('idle');
  useEffect(() => {
    // Not on the first load, when the query rows are as fresh as the import.
    if (status === 'finished' && previous.current !== 'idle') {
      void queryClient.invalidateQueries({ queryKey: ['searches'] });
    }
    previous.current = status;
  }, [status, queryClient]);

  const start = useCallback(async () => {
    setIsStarting(true);
    setError(null);

    try {
      await apiRequest('/searches/run-chunk', {
        method: 'POST',
        body: { csv_import_id: csvImportId },
        schema: RunChunkResponseSchema,
      });
    } catch (caught) {
      setError(caught instanceof Error ? caught.message : 'The run could not be started.');
    }

    // After a refusal too: a 409 means the status on screen is out of date.
    await queryClient.invalidateQueries({ queryKey: queryKeys.import(csvImportId) });
    setIsStarting(false);
  }, [csvImportId, queryClient]);

  return { status, isStarting, error, start };
}
