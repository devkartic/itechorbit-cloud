export class PrivateRequestError extends Error {
  constructor(
    message: string,
    public readonly status: number,
    public readonly code?: string,
  ) {
    super(message);
  }
}

export async function privateJson(
  url: string,
  body: Record<string, unknown>,
  method = 'POST',
  signal?: AbortSignal,
) {
  const cookie = document.cookie.split('; ').find((value) => value.startsWith('XSRF-TOKEN='));
  const csrf: Record<string, string> = cookie
    ? { 'X-XSRF-TOKEN': decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) }
    : { 'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content || '' };
  const response = await fetch(url, {
    method,
    signal,
    credentials: 'same-origin',
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      ...csrf,
    },
    body: JSON.stringify(body),
  });
  const result = response.status === 204 ? {} : await response.json();
  if (!response.ok)
    throw new PrivateRequestError(
      response.status === 423
        ? 'Confirm your password before continuing.'
        : Object.values(result.errors || {})
            .flat()
            .join(' ') ||
            result.message ||
            'The request could not be completed.',
      response.status,
      result.code || result.error?.code,
    );
  return result;
}
