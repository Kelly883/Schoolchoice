/**
 * Normalises errors from the Laravel API into a shape forms can render:
 * a headline message, the HTTP status (when there was a response), and
 * per-field validation messages from a 422 response.
 */
export interface ApiErrorInfo {
  message: string;
  status?: number;
  /** Machine-readable backend code, e.g. ACCOUNT_DISABLED, EMAIL_NOT_VERIFIED. */
  code?: string;
  fieldErrors: Record<string, string>;
}

interface ApiErrorBody {
  message?: string;
  code?: string;
  errors?: Record<string, string[] | string>;
}

export function parseApiError(error: unknown, fallback: string): ApiErrorInfo {
  const err = error as {
    response?: { status?: number; data?: ApiErrorBody };
    request?: unknown;
    message?: string;
    code?: string;
  };

  // Axios timeout (ECONNABORTED / ERR_CANCELED with a timeout message):
  // no response arrived, so this is distinct from a server refusal.
  if (
    err?.code === 'ECONNABORTED' ||
    (typeof err?.message === 'string' && /timeout/i.test(err.message))
  ) {
    return {
      message:
        'The server took too long to respond. Check your connection and try again.',
      fieldErrors: {},
    };
  }

  if (err?.response) {
    const { status, data } = err.response;
    const fieldErrors: Record<string, string> = {};

    if (data?.errors) {
      for (const [field, messages] of Object.entries(data.errors)) {
        fieldErrors[field] = Array.isArray(messages) ? messages[0] : messages;
      }
    }

    const firstFieldError = Object.values(fieldErrors)[0];
    return {
      // Prefer a specific validation message over Laravel's generic
      // "The given data was invalid." headline.
      message: firstFieldError || data?.message || fallback,
      status,
      code: data?.code,
      fieldErrors,
    };
  }

  if (err?.request) {
    return {
      message: 'Could not reach the server. Check your connection and try again.',
      fieldErrors: {},
    };
  }

  return { message: err?.message || fallback, fieldErrors: {} };
}
