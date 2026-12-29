/** Common JSON request headers; never persist or log a caller's token. */
export function jsonHeaders(token?: string): Record<string, string> {
  return {
    Accept: 'application/json',
    'Content-Type': 'application/json',
    ...(token !== undefined ? { Authorization: `Bearer ${token}` } : {}),
  };
}
