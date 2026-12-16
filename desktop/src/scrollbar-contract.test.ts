import { readdirSync, readFileSync } from "node:fs";
import { join, relative } from "node:path";
import { describe, expect, it } from "vitest";

const src = join(__dirname);
const walk = (dir: string): string[] =>
  readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
    const file = join(dir, entry.name);
    if (entry.isDirectory()) return walk(file);
    return /\.(css|svelte|ts)$/.test(entry.name) && !/\.test\./.test(entry.name)
      ? [file]
      : [];
  });

// Chrome ignores the -webkit- scrollbar parts and draws a thin bar with arrow buttons once
// scrollbar-width or scrollbar-color is set (scrollbar-color is inherited), so those belong
// inside @supports not selector(::-webkit-scrollbar), for Firefox, and the -webkit- parts
// style the bar everywhere else. Returns each declaration or utility class that breaks this.
function chromeScrollbarTraps(text: string, file: string): string[] {
  const found: string[] = [];
  if (/\.(jsx?|tsx?|svelte|html|php)$/.test(file)) {
    for (const m of text.matchAll(/\[scrollbar-(width|color):([^\]]+)\]/g)) {
      found.push(`${file}: utility class [scrollbar-${m[1]}:${m[2]}]`);
    }
    const styles = [...text.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)].map(
      (m) => m[1],
    );
    if (!file.endsWith(".svelte") && !file.endsWith(".html")) return found;
    text = styles.join("\n}\n");
  }
  const src = text
    .replace(/\/\*[\s\S]*?\*\//g, (m) => m.replace(/[^\n]/g, " "))
    .replace(
      /(^|[^:])\/\/[^\n]*/g,
      (m: string, p: string) => p + " ".repeat(m.length - p.length),
    );
  const stack: string[] = [];
  let start = 0;
  const check = (chunk: string) => {
    const m = chunk.match(/(?:^|[\s;{])scrollbar-(width|color)\s*:\s*([^;}]+)/);
    if (!m) return;
    const value = m[2].trim().toLowerCase();
    if (m[1] === "width" ? ["none", "auto"].includes(value) : value === "auto")
      return;
    if (
      stack.some((h) =>
        /@supports\s+not\s+selector\(\s*::-webkit-scrollbar\s*\)/.test(h),
      )
    )
      return;
    found.push(
      `${file}: scrollbar-${m[1]}: ${value} in ${stack.at(-1) ?? "(top level)"}`,
    );
  };
  for (let i = 0; i < src.length; i++) {
    const c = src[i];
    if (c === "{") {
      stack.push(src.slice(start, i).trim());
      start = i + 1;
    } else if (c === "}") {
      check(src.slice(start, i));
      stack.pop();
      start = i + 1;
    } else if (c === ";") {
      check(src.slice(start, i + 1));
      start = i + 1;
    }
  }
  return found;
}

describe("scrollbars", () => {
  it("sets the standard properties only for Firefox, so WebView2 keeps the -webkit- styling", () => {
    const found = walk(src).flatMap((file) =>
      chromeScrollbarTraps(readFileSync(file, "utf8"), relative(src, file)),
    );
    expect(found).toEqual([]);
  });
});
