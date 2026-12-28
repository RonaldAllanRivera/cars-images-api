import { Text, View } from 'react-native';

import type { RunStatus } from '@/api/hooks/useBulkRun';

interface Props {
  status: RunStatus;
  total: number;
  /** Queries that have run, failed ones included. */
  done: number;
  failed: number;
}

const COPY: Record<Exclude<RunStatus, 'idle'>, (counts: string) => string> = {
  queued: (counts) => `Waiting in line · ${counts}`,
  running: (counts) => `Running in the background · ${counts}`,
  paused: (counts) => `Paused · ${counts}`,
  cancelled: (counts) => `Cancelled · ${counts} ran`,
  finished: (counts) => `Finished · ${counts}`,
};

/** Display only: the server runs the queries, and useBulkRun watches it. */
export function RunProgress({ status, total, done, failed }: Props) {
  if (status === 'idle') return null;

  const percent = total > 0 ? Math.round((100 * done) / total) : 0;

  return (
    <View className="mb-6 gap-3 rounded-surface border border-border-strong bg-surface-raised p-3">
      <Text className="text-section text-text">{COPY[status](`${done} of ${total}`)}</Text>

      {failed > 0 ? <Text className="text-meta text-danger-text">{`${failed} failed`}</Text> : null}

      <View
        accessibilityRole="progressbar"
        accessibilityValue={{ min: 0, max: 100, now: percent }}
        className="h-1.5 overflow-hidden rounded-pill bg-surface-sunken"
      >
        {/* Not animated: the bar moves once per poll, and easing a step that
            rare is decoration. */}
        <View style={{ width: `${percent}%` }} className="h-full rounded-pill bg-accent" />
      </View>

      {status === 'queued' || status === 'running' ? (
        <Text className="text-meta text-text-secondary">
          The server keeps going even if you close the app.
        </Text>
      ) : null}
    </View>
  );
}
