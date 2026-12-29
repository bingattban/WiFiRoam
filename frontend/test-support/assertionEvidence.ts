import { appendFileSync } from 'node:fs';
import { afterEach, expect } from 'vitest';

afterEach(({ task }) => {
  const destination = process.env.WR_ASSERTION_LOG;
  if (!destination) return;
  appendFileSync(
    destination,
    JSON.stringify({ name: task.name, assertionCalls: expect.getState().assertionCalls }) + '\n',
  );
});
