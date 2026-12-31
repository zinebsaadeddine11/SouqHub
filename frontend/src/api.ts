export type User = {
  id: number;
  name: string;
  email: string;
  role: string;
  is_seller?: boolean;
  seller_permission?: 'owner' | 'catalog' | 'orders' | null;
};
export const API = import.meta.env.VITE_API_URL || (import.meta.env.DEV ? 'http://localhost:8000/api/v1' : '/api/v1');

export class ApiError extends Error {
  constructor(message: string, public status: number) {
    super(message);
  }
}

export function token() {
  return localStorage.getItem('souqhub_token');
}

export async function request<T>(path: string, options: RequestInit = {}): Promise<T> {
  const headers = new Headers(options.headers);
  headers.set('Accept', 'application/json');
  if (options.body && !(options.body instanceof FormData)) {
    headers.set('Content-Type', 'application/json');
  }
  if (token()) {
    headers.set('Authorization', `Bearer ${token()}`);
  }
  let response: Response;
  try {
    response = await fetch(`${API}${path}`, { ...options, headers });
  } catch {
    throw new Error('Cannot connect to the marketplace API. Check that the backend is running.');
  }
  const data = await response.json().catch(() => ({}));
  if (!response.ok) {
    const firstFieldError =
      data?.errors && typeof data.errors === 'object'
        ? Object.values(data.errors).flat().find((v) => typeof v === 'string')
        : null;
    throw new ApiError(firstFieldError || data.message || `Request failed (${response.status})`, response.status);
  }
  return data as T;
}

export const post = <T>(path: string, data: unknown, extraHeaders?: Record<string, string>) =>
  request<T>(path, { method: 'POST', body: JSON.stringify(data), headers: extraHeaders });

export function imageSource(path: string | null | undefined) {
  if (!path) return '/images/placeholder.svg';
  return path.startsWith('/api/v1/') ? `${API}${path.slice(7)}` : path;
}
