import { IS_HOSTINGER_BACKEND } from "./config";
// @ts-ignore
import { api as convexApi } from "@/convex/_generated/api";

function createHostingerApiProxy(): any {
  const moduleCache = new Map<string, any>();
  return new Proxy(
    {},
    {
      get(_target, moduleProp) {
        if (typeof moduleProp !== "string") return undefined;
        if (!moduleCache.has(moduleProp)) {
          const fnCache = new Map<string, any>();
          moduleCache.set(
            moduleProp,
            new Proxy(
              {},
              {
                get(_mTarget, fnProp) {
                  if (typeof fnProp !== "string") return undefined;
                  if (!fnCache.has(fnProp)) {
                    fnCache.set(fnProp, { _rpcPath: `${moduleProp}:${fnProp}` });
                  }
                  return fnCache.get(fnProp);
                },
              }
            )
          );
        }
        return moduleCache.get(moduleProp);
      },
    }
  );
}

export const api: typeof convexApi = IS_HOSTINGER_BACKEND
  ? createHostingerApiProxy()
  : convexApi;
