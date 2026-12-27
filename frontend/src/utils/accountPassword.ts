// Keep UX checks aligned with the authoritative account password rules in the API.
export function meetsAccountPasswordPolicy(password: string, minimum: number): boolean {
  const length = Array.from(password).length;
  return (
    length >= minimum && length <= 128 && /\p{N}/u.test(password) && /[\p{P}\p{S}]/u.test(password)
  );
}
