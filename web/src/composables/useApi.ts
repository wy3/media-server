export class ApiError extends Error {
  authExpired = false
  status = 0
}

/** POST /api wrapper with token injected from store getter. */
export function createApi(getToken: () => string, onUnauthorized: () => void) {
  return async function api<T = unknown>(name: string, args: unknown = []): Promise<T> {
    const res = await fetch('/api', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Auth-Token': getToken() },
      body: JSON.stringify({ name, args }),
    })
    if (res.status === 401) {
      onUnauthorized()
      const e = new ApiError('Unauthorized')
      e.authExpired = true
      e.status = 401
      throw e
    }
    if (res.status === 404) {
      const e = new ApiError('Endpoint not found')
      e.status = 404
      throw e
    }
    const data = await res.json() as { code?: number; msg?: string } & T
    if (data && typeof data === 'object' && !Array.isArray(data) && data.code !== undefined && data.code !== 200) {
      throw new ApiError(data.msg || 'Request failed')
    }
    return data
  }
}
