"use client";

import { ReactNode } from "react";
import { ConvexProvider, ConvexReactClient } from "convex/react";
import { IS_HOSTINGER_BACKEND } from "@/lib/backend/config";

const convexUrl =
  process.env.NEXT_PUBLIC_CONVEX_URL || "https://majestic-setter-702.convex.cloud";

const convex = IS_HOSTINGER_BACKEND ? null : new ConvexReactClient(convexUrl);

export default function ConvexClientProvider({
  children,
}: {
  children: ReactNode;
}) {
  if (IS_HOSTINGER_BACKEND || !convex) {
    return <>{children}</>;
  }
  return <ConvexProvider client={convex}>{children}</ConvexProvider>;
}
