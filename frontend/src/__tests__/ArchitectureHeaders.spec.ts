import { describe, expect, it } from 'vitest';
import { jsonHeaders } from '../api/headers';

describe('Shared JSON request boundary', () => {
  it('keeps public requests free of authorization', () => {
    expect(jsonHeaders()).toEqual({
      Accept: 'application/json',
      'Content-Type': 'application/json',
    });
  });

  it('preserves authenticated request headers without retaining a previous token', () => {
    expect(jsonHeaders('token-one')).toEqual({
      Accept: 'application/json',
      'Content-Type': 'application/json',
      Authorization: 'Bearer token-one',
    });
    expect(jsonHeaders('token-two').Authorization).toBe('Bearer token-two');
    expect(jsonHeaders()).not.toHaveProperty('Authorization');
  });
});
