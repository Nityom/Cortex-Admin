import { HOSTINGER_API_BASE } from "./config";

type Listener = () => void;
const listeners = new Set<Listener>();
const queryCache = new Map<string, any>();
const inflightRequests = new Map<string, Promise<any>>();

export function subscribeBackendInvalidation(listener: Listener): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

export function invalidateBackendQueries(): void {
  for (const listener of listeners) {
    try {
      listener();
    } catch {}
  }
}

export function getCachedRpcResult(cacheKey: string): any {
  return queryCache.has(cacheKey) ? queryCache.get(cacheKey) : undefined;
}

export function extractRpcPath(ref: any): string {
  if (typeof ref === "string") return ref;
  if (ref && typeof ref._rpcPath === "string") return ref._rpcPath;
  throw new Error("Invalid Hostinger RPC reference");
}

export async function callHostingerRpc<T = any>(
  ref: any,
  args: Record<string, any> = {},
  type: "query" | "mutation" | "action" = "query",
  signal?: AbortSignal
): Promise<T> {
  const path = extractRpcPath(ref);
  const body = JSON.stringify({ path, type, args: args ?? {} });
  const cacheKey = `${path}::${body}`;

  if (type === "query" && inflightRequests.has(cacheKey)) {
    return inflightRequests.get(cacheKey)!;
  }

  const exec = async (): Promise<T> => {
    const res = await fetch(`${HOSTINGER_API_BASE}/rpc.php`, {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body,
      signal,
    });
    const text = await res.text();
    let json: any;
    try {
      json = text ? JSON.parse(text) : {};
    } catch {
      throw new Error(`Invalid server response from ${path}`);
    }
    if (!res.ok || json.status === "error") {
      throw new Error(json.errorMessage || `RPC failed (${res.status}) for ${path}`);
    }
    if (type === "query") {
      queryCache.set(cacheKey, json.value);
    } else if (type === "mutation") {
      queryCache.clear();
      invalidateBackendQueries();
    }
    return json.value as T;
  };

  if (type === "query") {
    const promise = exec().finally(() => {
      inflightRequests.delete(cacheKey);
    });
    inflightRequests.set(cacheKey, promise);
    return promise;
  }

  return exec();
}
