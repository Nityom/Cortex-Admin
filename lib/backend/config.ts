export const IS_HOSTINGER_BACKEND = process.env.NEXT_PUBLIC_BACKEND === "hostinger";

export const HOSTINGER_API_BASE = (
  process.env.NEXT_PUBLIC_HOSTINGER_API_URL || "/api"
).replace(/\/+$/, "");

export const HOSTINGER_SITE_URL = (
  process.env.NEXT_PUBLIC_HOSTINGER_SITE_URL || ""
).replace(/\/+$/, "");
