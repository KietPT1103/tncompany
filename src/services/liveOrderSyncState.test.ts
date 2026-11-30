import assert from 'node:assert/strict';
import test from 'node:test';
import { LiveOrderSyncState } from './liveOrderSyncState.ts';

test('protects edits from snapshots started before or during a save', () => {
  const state = new LiveOrderSyncState();
  const before = state.snapshot();
  const revision = state.edit('A');
  const during = state.snapshot();
  state.saved('A', revision);
  assert.equal(state.protectedKeys(before).has('A'), true);
  assert.equal(state.protectedKeys(during).has('A'), true);
  assert.equal(state.protectedKeys(state.snapshot()).has('A'), false);
});

test('an older save cannot acknowledge newer typing or a failed save', () => {
  const state = new LiveOrderSyncState();
  const first = state.edit('A');
  state.edit('A');
  state.saved('A', first);
  assert.deepEqual([...state.protectedKeys(state.snapshot())], ['A']);
});

test('writes to the same bill finish in order, including after failure', async () => {
  const state = new LiveOrderSyncState();
  const calls: string[] = [];
  let release!: () => void;
  const first = state.enqueue('A', async () => {
    calls.push('first');
    await new Promise<void>(resolve => { release = resolve; });
    throw new Error('offline');
  });
  const second = state.enqueue('A', async () => { calls.push('second'); });
  await Promise.resolve();
  assert.deepEqual(calls, ['first']);
  release();
  await assert.rejects(first, /offline/);
  await second;
  assert.deepEqual(calls, ['first', 'second']);
});
