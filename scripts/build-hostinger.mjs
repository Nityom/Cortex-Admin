import { execSync } from "node:child_process";
import fs from "node:fs";
import path from "node:path";

const root = process.cwd();
const outDir = path.join(root, "out");
const phpSrc = path.join(root, "php-api");
const apiDest = path.join(outDir, "api");

console.log("Building Cortex-Admin static export for Hostinger (MySQL + PHP 8.3)...");
execSync("npx next build", {
  stdio: "inherit",
  env: {
    ...process.env,
    NEXT_PUBLIC_BACKEND: "hostinger",
    NEXT_PUBLIC_HOSTINGER_API_URL: process.env.NEXT_PUBLIC_HOSTINGER_API_URL || "/api",
  },
});

fs.mkdirSync(apiDest, { recursive: true });
fs.cpSync(phpSrc, apiDest, {
  recursive: true,
  filter: (src) => {
    const base = path.basename(src);
    if (base === "uploads" || base === "root.htaccess") return false;
    return true;
  },
});

const htaccessSrc = path.join(phpSrc, "root.htaccess");
if (fs.existsSync(htaccessSrc)) {
  fs.copyFileSync(htaccessSrc, path.join(outDir, ".htaccess"));
}

console.log("Hostinger build bundle ready at:", outDir);
