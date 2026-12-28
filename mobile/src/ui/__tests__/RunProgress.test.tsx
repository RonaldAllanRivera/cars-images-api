import { render, screen } from '@testing-library/react-native';

import { RunProgress } from '../RunProgress';

const counts = { total: 58, done: 12, failed: 0 };
const NOTE = 'The server keeps going even if you close the app.';

describe('<RunProgress />', () => {
  it.each([
    ['queued', 'Waiting in line · 12 of 58', true],
    ['running', 'Running in the background · 12 of 58', true],
    ['paused', 'Paused · 12 of 58', false],
    ['cancelled', 'Cancelled · 12 of 58 ran', false],
    ['finished', 'Finished · 12 of 58', false],
  ] as const)('describes a %s import', (status, copy, hasNote) => {
    render(<RunProgress {...counts} status={status} />);

    expect(screen.getByText(copy)).toBeTruthy();
    expect(screen.queryByText(NOTE) !== null).toBe(hasNote);
    expect(screen.queryByText(/failed/)).toBeNull();
  });

  it('shows failures on their own line', () => {
    render(<RunProgress {...counts} failed={2} status="running" />);

    expect(screen.getByText('2 failed')).toBeTruthy();
  });

  it('renders nothing when idle', () => {
    render(<RunProgress {...counts} status="idle" />);

    expect(screen.queryByText(/of 58/)).toBeNull();
  });

  it('offers no pause or resume', () => {
    const { rerender } = render(<RunProgress {...counts} status="running" />);
    expect(screen.queryByText('Pause')).toBeNull();

    rerender(<RunProgress {...counts} status="paused" />);
    expect(screen.queryByText('Resume')).toBeNull();
  });
});
