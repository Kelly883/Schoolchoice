/**
 * Client-side mirror of the backend password policy for NEW passwords
 * (register, password-reset completion, settings change, admin-set
 * initial passwords): 10-72 characters. The 72 cap is bcrypt's input
 * limit — longer passwords would be silently truncated server-side.
 *
 * Login must NOT use this: existing accounts may still have legacy
 * passwords shorter than 10 characters and must be able to sign in.
 */
export const PASSWORD_MIN_LENGTH = 10;
export const PASSWORD_MAX_LENGTH = 72;

export const PASSWORD_POLICY_HINT = `Between ${PASSWORD_MIN_LENGTH} and ${PASSWORD_MAX_LENGTH} characters.`;

/** Returns an error message, or null when the password satisfies the policy. */
export function validateNewPassword(password: string): string | null {
  if (password.length < PASSWORD_MIN_LENGTH || password.length > PASSWORD_MAX_LENGTH) {
    return `Password must be between ${PASSWORD_MIN_LENGTH} and ${PASSWORD_MAX_LENGTH} characters.`;
  }
  return null;
}
