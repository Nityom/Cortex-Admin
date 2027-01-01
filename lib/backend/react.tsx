"use client";

import { useCallback, useEffect, useState } from "react";
import {
  ConvexProvider as RealConvexProvider,
  ConvexReactClient as RealConvexReactClient,
  useAction as realUseAction,
  useMutation as realUseMutation,
  useQuery as realUseQuery,
} from "convex/react";
import { IS_HOSTINGER_BACKEND } from "./config";
import {
  callHostingerRpc,
  extractRpcPath,
  getCachedRpcResult,
  subscribeBackendInvalidation,
} from "./rpc";

function useHostingerQuery(ref: any, args?: any): any {
  const isSkipped = args === "skip";
  const path = extractRpcPath(ref);
  const serializedArgs = isSkipped ? "__SKIP__" : JSON.stringify(args ?? {});
  const cacheKey = `${path}::${JSON.stringify({
    path,
    type: "query",
    args: isSkipped ? {} : (args ?? {}),
  })}`;

  const [data, setData] = useState<any>(() =>
    isSkipped ? undefined : getCachedRpcResult(cacheKey)
  );
  const [tick, setTick] = useState(0);

  useEffect(() => {
    if (isSkipped) {
      setData(undefined);
      return;
    }

    const cached = getCachedRpcResult(cacheKey);
    if (cached !== undefined) {
      setData(cached);
    }

    let cancelled = false;
    const controller = new AbortController();
    const parsedArgs = JSON.parse(serializedArgs);

    callHostingerRpc({ _rpcPath: path }, parsedArgs, "query", controller.signal)
      .then((value) => {
        if (!cancelled) {
          setData(value);
        }
      })
      .catch((err) => {
        if (!cancelled && err?.name !== "AbortError") {
          console.error(`Hostinger query error (${path}):`, err);
        }
      });

    return () => {
      cancelled = true;
      controller.abort();
    };
  }, [path, serializedArgs, isSkipped, tick, cacheKey]);

  useEffect(() => {
    if (isSkipped) return;
    const unsub = subscribeBackendInvalidation(() => {
      setTick((t) => t + 1);
    });
    const timer = window.setInterval(() => {
      if (document.visibilityState === "visible") {
        setTick((t) => t + 1);
      }
    }, 15000);
    return () => {
      unsub();
      window.clearInterval(timer);
    };
  }, [isSkipped]);

  return isSkipped ? undefined : data;
}

function useHostingerMutation(ref: any): (args?: any) => Promise<any> {
  const path = extractRpcPath(ref);
  return useCallback(
    (args: any = {}) => callHostingerRpc({ _rpcPath: path }, args, "mutation"),
    [path]
  );
}

function useHostingerAction(ref: any): (args?: any) => Promise<any> {
  const path = extractRpcPath(ref);
  return useCallback(
    (args: any = {}) => callHostingerRpc({ _rpcPath: path }, args, "action"),
    [path]
  );
}

export const useQuery = (
  IS_HOSTINGER_BACKEND ? useHostingerQuery : realUseQuery
) as typeof realUseQuery;

export const useMutation = (
  IS_HOSTINGER_BACKEND ? useHostingerMutation : realUseMutation
) as typeof realUseMutation;

export const useAction = (
  IS_HOSTINGER_BACKEND ? useHostingerAction : realUseAction
) as typeof realUseAction;

export const ConvexProvider = RealConvexProvider;
export const ConvexReactClient = RealConvexReactClient;
