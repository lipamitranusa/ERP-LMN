#!/usr/bin/env node
/**
 * Membuat diagram alur (flowchart) untuk manual ERP Akreditasi Faskes.
 *
 *   docs/manual/diagrams/*.svg   — sumber vektor, bisa disisipkan di Word
 *   docs/manual/diagrams/*.png   — render 1600×900 @2x untuk PowerPoint
 *
 * Jalankan: node scripts/build-diagrams.mjs
 */
import fs from "node:fs";
import path from "node:path";
import { spawn } from "node:child_process";
import { fileURLToPath } from "node:url";

// Data langkah berasal dari scripts/diagram-meta.mjs supaya gambar diagram
// dan teks di dokumen DOCX memakai sumber yang sama.
import {
  SIKLUS_STAGES,
  PENDAFTARAN_STEPS,
  KEUANGAN_PENDAPATAN,
  KEUANGAN_PELUNASAN,
  HONOR_STEPS,
  SURVEI_ROWS,
} from "./diagram-meta.mjs";

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");
const OUT = path.join(ROOT, "docs", "manual", "diagrams");
const CHROME =
  process.env.CHROME_PATH || "C:/Program Files/Google/Chrome/Application/chrome.exe";
const PORT = Number(process.env.DIAGRAM_PORT || 9355);

// ─── token desain ───────────────────────────────────────────────────────────
const C = {
  brand500: "#4CAF50",
  brand600: "#43A047",
  brand700: "#2E7D32",
  brand900: "#1B5E20",
  brand50: "#E8F5E9",
  brand100: "#D1E7D2",
  slate50: "#F8FAFC",
  slate100: "#F1F5F9",
  slate200: "#E2E8F0",
  slate400: "#94A3B8",
  slate500: "#64748B",
  slate600: "#475569",
  slate700: "#334155",
  slate800: "#1E293B",
  slate900: "#0F172A",
  white: "#FFFFFF",
  amber: "#B45309",
  amberBg: "#FEF3C7",
  blue: "#1D4ED8",
  blueBg: "#DBEAFE",
  rose: "#9F1239",
  roseBg: "#FFE4E6",
};

const FONT = "'Segoe UI','Inter',system-ui,sans-serif";

// ─── util SVG ───────────────────────────────────────────────────────────────
const esc = (s) =>
  String(s)
    .replace(/&/g, "&amp;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;");

/** Membungkus teks ke beberapa baris berdasarkan perkiraan lebar karakter. */
function wrap(text, maxChars) {
  const words = String(text).split(/\s+/);
  const lines = [];
  let line = "";
  for (const w of words) {
    if (!line) line = w;
    else if (line.length + 1 + w.length <= maxChars) line += " " + w;
    else {
      lines.push(line);
      line = w;
    }
  }
  if (line) lines.push(line);
  return lines;
}

function text(x, y, content, opts = {}) {
  const {
    size = 18,
    weight = 400,
    fill = C.slate800,
    anchor = "start",
    lh = 1.35,
    maxChars = 999,
    italic = false,
  } = opts;
  const lines = Array.isArray(content) ? content : wrap(content, maxChars);
  const spans = lines
    .map(
      (l, i) =>
        `<tspan x="${x}" dy="${i === 0 ? 0 : size * lh}">${esc(l)}</tspan>`,
    )
    .join("");
  return `<text x="${x}" y="${y}" font-family="${FONT}" font-size="${size}" font-weight="${weight}" fill="${fill}" text-anchor="${anchor}"${italic ? ' font-style="italic"' : ""}>${spans}</text>`;
}

/** Kotak rounded dengan judul dan daftar baris. */
function card({ x, y, w, h, fill = C.white, stroke = C.slate200, sw = 2, rx = 14 }) {
  return `<rect x="${x}" y="${y}" width="${w}" height="${h}" rx="${rx}" fill="${fill}" stroke="${stroke}" stroke-width="${sw}"/>`;
}

/** Badge lingkaran untuk nomor tahap. */
function badge(cx, cy, r, label, fill = C.brand500) {
  return (
    `<circle cx="${cx}" cy="${cy}" r="${r}" fill="${fill}"/>` +
    text(cx, cy + r * 0.36, label, {
      size: r * 1.1,
      weight: 700,
      fill: C.white,
      anchor: "middle",
    })
  );
}

function arrow(x1, y1, x2, y2, opts = {}) {
  const { color = C.slate400, sw = 3, dash = "", head = 10 } = opts;
  const ang = Math.atan2(y2 - y1, x2 - x1);
  const bx = x2 - head * Math.cos(ang);
  const by = y2 - head * Math.sin(ang);
  return (
    `<line x1="${x1}" y1="${y1}" x2="${bx}" y2="${by}" stroke="${color}" stroke-width="${sw}"${dash ? ` stroke-dasharray="${dash}"` : ""} stroke-linecap="round"/>` +
    `<polygon points="${x2},${y2} ${x2 - head * Math.cos(ang - 0.42)},${y2 - head * Math.sin(ang - 0.42)} ${x2 - head * Math.cos(ang + 0.42)},${y2 - head * Math.sin(ang + 0.42)}" fill="${color}"/>`
  );
}

/** Garis Decision (diamond) sebagai poligon. */
function diamond(cx, cy, w, h, fill = C.amberBg, stroke = "#D97706") {
  return `<polygon points="${cx},${cy - h / 2} ${cx + w / 2},${cy} ${cx},${cy + h / 2} ${cx - w / 2},${cy}" fill="${fill}" stroke="${stroke}" stroke-width="2.5"/>`;
}

/** Latar judul + garis aksen, dipakai di semua diagram. */
function header(title, subtitle) {
  return (
    `<rect x="0" y="0" width="1600" height="128" fill="${C.white}"/>` +
    `<rect x="0" y="124" width="1600" height="4" fill="${C.brand500}"/>` +
    `<rect x="64" y="40" width="8" height="52" rx="4" fill="${C.brand500}"/>` +
    text(92, 74, title, { size: 36, weight: 700, fill: C.slate900 }) +
    text(92, 110, subtitle, { size: 19, fill: C.slate500 })
  );
}

const svgDoc = (body, defs = "") =>
  `<svg xmlns="http://www.w3.org/2000/svg" width="1600" height="900" viewBox="0 0 1600 900" font-family="${FONT}"><defs>${defs}</defs><rect width="1600" height="900" fill="${C.slate50}"/>${body}</svg>`;

// ─── diagram 1: tujuh tahap siklus ─────────────────────────────────────────
function diagramSiklus() {
  const stages = SIKLUS_STAGES;

  const w = 340;
  const h = 168;
  const gap = 36;
  const x0 = 64;
  const row1Y = 196;
  const row2Y = 470;

  let body = header(
    "Tujuh tahap siklus akreditasi",
    "Setiap tahap hanya terbuka setelah syarat sebelumnya terpenuhi — inilah gatekeeper sistem.",
  );

  // Baris 1: tahap 1–4
  stages.slice(0, 4).forEach((s, i) => {
    const x = x0 + i * (w + gap);
    body += card({ x, y: row1Y, w, h, fill: C.white, stroke: C.brand100, sw: 2.5 });
    body += `<rect x="${x}" y="${row1Y}" width="${w}" height="6" rx="3" fill="${C.brand500}"/>`;
    body += badge(x + 42, row1Y + 52, 21, s.n);
    body += text(x + 78, row1Y + 62, s.name, { size: 25, weight: 700, fill: C.slate900 });
    body += text(x + 78, row1Y + 92, s.who, { size: 16, weight: 600, fill: C.brand700 });
    body += text(x + 26, row1Y + 128, s.desc, { size: 16, fill: C.slate600, maxChars: 32 });
    if (i < 3) body += arrow(x + w + 6, row1Y + h / 2, x + w + gap - 6, row1Y + h / 2);
  });

  // Penghubung baris 1 → 2
  body += arrow(x0 + 3 * (w + gap) + w / 2, row1Y + h + 8, x0 + 3 * (w + gap) + w / 2, row2Y - 14, { color: C.brand600 });

  // Baris 2: tahap 5–7
  stages.slice(4).forEach((s, i) => {
    const x = x0 + 3 * (w + gap) - i * (w + gap);
    body += card({ x, y: row2Y, w, h, fill: C.white, stroke: C.brand100, sw: 2.5 });
    body += `<rect x="${x}" y="${row2Y}" width="${w}" height="6" rx="3" fill="${C.brand500}"/>`;
    body += badge(x + 42, row2Y + 52, 21, s.n, C.brand700);
    body += text(x + 78, row2Y + 62, s.name, { size: 25, weight: 700, fill: C.slate900 });
    body += text(x + 78, row2Y + 92, s.who, { size: 16, weight: 600, fill: C.brand700 });
    body += text(x + 26, row2Y + 128, s.desc, { size: 16, fill: C.slate600, maxChars: 32 });
    if (i < 2) body += arrow(x - gap + 6, row2Y + h / 2, x - 6, row2Y + h / 2);
  });

  // Legenda gatekeeper
  const ly = 720;
  body += card({ x: 64, y: ly, w: 1472, h: 122, fill: C.white, stroke: C.slate200, sw: 2 });
  body += text(92, ly + 38, "Yang mengunci apa", { size: 20, weight: 700, fill: C.slate900 });
  body += badge(92 + 16, ly + 74, 13, "2", C.amber);
  body += text(122, ly + 80, "Validasi butuh berkas lengkap", { size: 16, fill: C.slate600 });
  body += badge(452, ly + 74, 13, "3", C.amber);
  body += text(482, ly + 80, "Kontrak butuh PKS ditandatangani Faskes", { size: 16, fill: C.slate600 });
  body += badge(902, ly + 74, 13, "4", C.amber);
  body += text(932, ly + 80, "Pembayaran butuh invoice lunas", { size: 16, fill: C.slate600 });
  body += badge(1222, ly + 74, 13, "7", C.amber);
  body += text(1252, ly + 80, "Selesai = tahapan 7 + invoice lunas", { size: 16, fill: C.slate600 });

  return svgDoc(body);
}

// ─── diagram 2: alur pendaftaran dari sisi Faskes ──────────────────────────
function diagramPendaftaran() {
  const steps = PENDAFTARAN_STEPS;

  let body = header(
    "Alur pendaftaran sampai selesai",
    "Sudut pandang Faskes: delapan langkah, dengan satu jalur perbaikan kalau dokumen belum lengkap.",
  );

  const x = 360;
  const bw = 900;
  const bh = 74;
  let y = 172;

  const tone = (t) =>
    ({
      faskes: { fill: C.white, stroke: C.brand100, who: C.brand50, whoColor: C.brand900 },
      internal: { fill: C.white, stroke: "#BFDBFE", who: C.blueBg, whoColor: C.blue },
      done: { fill: C.brand50, stroke: C.brand500, who: C.brand100, whoColor: C.brand900 },
    })[t];

  steps.forEach((s, i) => {
    const g = tone(s.tone);
    const isDecision = Boolean(s.decision);

    // Kolom.actor
    body += card({ x: 64, y: y + 8, w: 250, h: bh - 16, fill: g.who, stroke: g.stroke, sw: 2, rx: 10 });
    body += text(189, y + bh / 2 + 6, s.who, {
      size: 17, weight: 700, fill: g.whoColor, anchor: "middle",
    });

    if (isDecision) {
      body += diamond(x + bw / 2, y + bh / 2, bw, bh + 24, C.amberBg, "#D97706");
      body += text(x + bw / 2, y + bh / 2 - 4, s.t, {
        size: 22, weight: 700, fill: "#92400E", anchor: "middle",
      });
      body += text(x + bw / 2, y + bh / 2 + 26, s.s, {
        size: 15, fill: "#92400E", anchor: "middle",
      });
    } else {
      body += card({ x, y, w: bw, h: bh, fill: g.fill, stroke: g.stroke, sw: 2.5, rx: 12 });
      body += badge(x + 40, y + bh / 2, 20, String(i + 1), s.tone === "done" ? C.brand700 : C.brand500);
      body += text(x + 78, y + 32, s.t, { size: 22, weight: 700, fill: C.slate900 });
      body += text(x + 78, y + 58, s.s, { size: 16, fill: C.slate600 });
    }

    if (i < steps.length - 1) {
      body += arrow(x + bw / 2, y + bh + (isDecision ? 12 : 0), x + bw / 2, y + bh + 38, {
        color: C.slate400,
      });
    }
    y += bh + 38;
  });

  // Jalur "perlu perbaikan" kembali ke unggah dokumen
  const dy = 172 + 2 * (bh + 38);
  body += `<path d="M ${x} ${dy + bh / 2} L 340 ${dy + bh / 2} L 340 ${172 + (bh + 38) + bh / 2} L ${x - 6} ${172 + (bh + 38) + bh / 2}" fill="none" stroke="${C.rose}" stroke-width="3" stroke-dasharray="8 6"/>`;
  body += text(346, dy - 10, "Perlu perbaikan", { size: 17, weight: 600, fill: C.rose });
  body += text(346, dy + 14, "dokumen dikembalikan", { size: 15, fill: C.rose });
  body += text(x + bw / 2 + 24, dy - 14, "Lengkap", { size: 17, weight: 600, fill: "#92400E" });

  return svgDoc(body);
}

// ─── diagram 3: alur keuangan & akuntansi ──────────────────────────────────
function diagramKeuangan() {
  let body = header(
    "Alur keuangan & akuntansi",
    "Pendapatan diakui saat invoice terbit; pelunasan dicatat terpisah pada settlement.",
  );

  const X0 = 64;

  // ── Band A: pengakuan pendapatan (jurnal akrual)
  body += text(X0, 176, "Pengakuan pendapatan — jurnal akrual", {
    size: 20, weight: 700, fill: C.brand900,
  });

  const bandA = KEUANGAN_PENDAPATAN;
  const aw = 320;
  const agap = 64;
  const ay = 200;
  const ah = 132;
  bandA.forEach((b, i) => {
    const x = X0 + i * (aw + agap);
    const fill = b.tone === "amber" ? C.amberBg : b.tone === "green" ? C.brand50 : C.white;
    const stroke = b.tone === "amber" ? "#D97706" : b.tone === "green" ? C.brand500 : C.slate200;
    const titleFill = b.tone === "amber" ? "#92400E" : b.tone === "green" ? C.brand900 : C.slate900;
    body += card({ x, y: ay, w: aw, h: ah, fill, stroke, sw: 2.5 });
    body += badge(x + 40, ay + 40, 19, String(i + 1), b.tone === "amber" ? "#D97706" : C.brand500);
    body += text(x + 72, ay + 48, b.t, { size: 20, weight: 700, fill: titleFill });
    body += text(x + 26, ay + 90, b.s, { size: 15, fill: b.tone === "plain" ? C.slate600 : titleFill, maxChars: 30 });
    if (i < bandA.length - 1) {
      body += arrow(x + aw + 8, ay + ah / 2, x + aw + agap - 8, ay + ah / 2, { color: C.slate400 });
    }
  });

  // Penghubung dari band A ke band B: invoice terbit -> Faskes membayar
  body += arrow(X0 + aw + agap + aw / 2, ay + ah + 10, X0 + aw + agap + aw / 2, 420, {
    color: C.slate400,
  });
  body += text(X0 + aw + agap + aw / 2 + 16, 380, "Invoice masuk ke tagihan Faskes", {
    size: 15, fill: C.slate500,
  });

  // ── Band B: pelunasan
  body += text(X0, 452, "Pelunasan — jurnal kas & settlement", {
    size: 20, weight: 700, fill: C.brand900,
  });

  const bandB = KEUANGAN_PELUNASAN;
  const bw2 = 256;
  const bgap = 48;
  const by = 476;
  const bh2 = 132;
  bandB.forEach((b, i) => {
    const x = X0 + i * (bw2 + bgap);
    const fill = b.tone === "amber" ? C.amberBg : b.tone === "green" ? C.brand50 : C.white;
    const stroke = b.tone === "amber" ? "#D97706" : b.tone === "green" ? C.brand500 : C.slate200;
    const titleFill = b.tone === "amber" ? "#92400E" : b.tone === "green" ? C.brand900 : C.slate900;
    body += card({ x, y: by, w: bw2, h: bh2, fill, stroke, sw: 2.5 });
    body += badge(x + 36, by + 40, 19, String(i + 1), b.tone === "amber" ? "#D97706" : C.brand500);
    body += text(x + 66, by + 48, b.t, { size: 19, weight: 700, fill: titleFill });
    body += text(x + 24, by + 90, b.s, { size: 15, fill: b.tone === "plain" ? C.slate600 : titleFill, maxChars: 24 });
    if (i < bandB.length - 1) {
      body += arrow(x + bw2 + 6, by + bh2 / 2, x + bw2 + bgap - 6, by + bh2 / 2, { color: C.slate400 });
    }
  });

  // ── Baris bawah: honor & pajak
  body += card({ x: X0, y: 660, w: 1472, h: 178, fill: C.white, stroke: C.slate200, sw: 2 });
  body += text(X0 + 28, 700, "Alur honor tenaga ahli", { size: 21, weight: 700, fill: C.slate900 });
  const steps = HONOR_STEPS;
  const sw2 = 250;
  steps.forEach((s, i) => {
    const x = X0 + 28 + i * (sw2 + 24);
    body += card({ x, y: 726, w: sw2, h: 62, fill: C.brand50, stroke: C.brand100, sw: 2, rx: 10 });
    body += text(x + sw2 / 2, 764, s, { size: 18, weight: 600, fill: C.brand900, anchor: "middle" });
    if (i < steps.length - 1) body += arrow(x + sw2 + 4, 757, x + sw2 + 20, 757, { color: C.brand600 });
  });
  body += text(X0 + 28, 814, "Honor diakui saat workload terakru, dibayar setelah verifikasi, dan dipotong pajak sebelum dibayarkan.", {
    size: 15, fill: C.slate500, maxChars: 150,
  });

  return svgDoc(body);
}

// ─── diagram 4: survei, verifikasi, rekomendasi ────────────────────────────
function diagramSurvei() {
  let body = header(
    "Alur survei, verifikasi & rekomendasi",
    "Dari surat tugas sampai rekomendasi disetujui oleh Rekomendator.",
  );

  const rows = SURVEI_ROWS;

  const x = 360;
  const w = 760;
  const h = 76;
  const gap = 32;
  let y = 176;

  rows.forEach((r, i) => {
    const stroke = r.tone === "done" ? C.brand500 : r.tone === "admin" ? "#93C5FD" : C.brand100;
    const fill = r.tone === "done" ? C.brand50 : C.white;
    const whoFill = r.tone === "done" ? C.brand100 : r.tone === "admin" ? C.blueBg : C.brand50;
    const whoColor = r.tone === "done" ? C.brand900 : r.tone === "admin" ? C.blue : C.brand900;

    body += card({ x: 64, y: y + 6, w: 250, h: h - 12, fill: whoFill, stroke, sw: 2, rx: 10 });
    body += text(189, y + h / 2 + 6, r.who, { size: 17, weight: 700, fill: whoColor, anchor: "middle" });

    body += card({ x, y, w, h, fill, stroke, sw: 2.5, rx: 12 });
    body += badge(x + 42, y + h / 2, 20, String(i + 1), r.tone === "done" ? C.brand700 : C.brand500);
    body += text(x + 80, y + 32, r.t, { size: 21, weight: 700, fill: C.slate900 });
    body += text(x + 80, y + 58, r.s, { size: 16, fill: C.slate600 });
    if (i < rows.length - 1) body += arrow(x + w / 2, y + h + 6, x + w / 2, y + h + gap - 6, { color: C.slate400 });
    y += h + gap;
  });

  // Cabang laporan kendala dari baris laporan pengerjaan
  const ky = 176 + 2 * (h + gap);
  body += `<path d="M ${x + w} ${ky + h / 2} L ${x + w + 40} ${ky + h / 2} L ${x + w + 40} ${ky - 34} L ${x + w + 100} ${ky - 34}" fill="none" stroke="${C.rose}" stroke-width="2.5" stroke-dasharray="7 5"/>`;
  body += card({ x: x + w + 110, y: ky - 62, w: 300, h: 58, fill: C.roseBg, stroke: "#FB7185", sw: 2, rx: 10 });
  body += text(x + w + 126, ky - 26, "Lapor kendala", { size: 17, weight: 700, fill: C.rose });
  body += text(x + w + 126, ky - 4, "dicatat terpisah dari laporan", { size: 14, fill: C.rose });

  body += text(64, 856, "Survei hanya dilakukan bila invoice lunas dan surat tugas sudah terbit. Rekomendasi disetujui Rekomendator sebelum siklus dinyatakan tuntas.", {
    size: 15, fill: C.slate500, maxChars: 160,
  });

  return svgDoc(body);
}

// ─── daftar diagram ────────────────────────────────────────────────────────
// Metadata teks (judul, kelompok langkah) ada di scripts/diagram-meta.mjs.
const DIAGRAMS = [
  { slug: "alur-siklus", title: "Alur siklus akreditasi", svg: diagramSiklus },
  { slug: "alur-pendaftaran", title: "Alur pendaftaran", svg: diagramPendaftaran },
  { slug: "alur-keuangan", title: "Alur keuangan", svg: diagramKeuangan },
  { slug: "alur-survei", title: "Alur survei", svg: diagramSurvei },
];
// ─── render SVG → PNG lewat Chrome headless ─────────────────────────────────
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function launchChrome() {
  const child = spawn(
    CHROME,
    [
      "--headless=new",
      `--remote-debugging-port=${PORT}`,
      `--user-data-dir=${path.join(OUT, ".chrome-profile")}`,
      "--no-first-run",
      "--no-default-browser-check",
      "--disable-gpu",
      "--hide-scrollbars",
      "--allow-file-access-from-files",
      "about:blank",
    ],
    { stdio: "ignore", detached: false },
  );
  child.unref();

  let wsUrl = null;
  for (let i = 0; i < 60; i++) {
    try {
      const res = await fetch(`http://127.0.0.1:${PORT}/json/version`);
      if (res.ok) {
        wsUrl = (await res.json()).webSocketDebuggerUrl;
        break;
      }
    } catch {
      /* chrome belum siap */
    }
    await sleep(250);
  }
  if (!wsUrl) {
    child.kill();
    throw new Error("Chrome tidak siap dalam 15 detik.");
  }

  const ws = new WebSocket(wsUrl);
  await new Promise((resolve, reject) => {
    ws.addEventListener("open", resolve, { once: true });
    ws.addEventListener("error", reject, { once: true });
  });

  let seq = 0;
  const pending = new Map();
  ws.addEventListener("message", (ev) => {
    const msg = JSON.parse(ev.data);
    if (msg.id && pending.has(msg.id)) {
      const { resolve, reject } = pending.get(msg.id);
      pending.delete(msg.id);
      msg.error ? reject(new Error(JSON.stringify(msg.error))) : resolve(msg.result);
    }
  });
  const send = (method, params = {}, sessionId) => {
    const id = ++seq;
    const payload = { id, method, params };
    if (sessionId) payload.sessionId = sessionId;
    ws.send(JSON.stringify(payload));
    return new Promise((resolve, reject) => {
      pending.set(id, { resolve, reject });
      setTimeout(() => {
        if (pending.has(id)) {
          pending.delete(id);
          reject(new Error(`Timeout: ${method}`));
        }
      }, 45000);
    });
  };

  return { send, close: () => ws.close(), kill: () => child.kill() };
}

async function renderPng(send, svgPath, pngPath) {
  const { targetId } = await send("Target.createTarget", { url: "about:blank" });
  const { sessionId } = await send("Target.attachToTarget", { targetId, flatten: true });
  await send("Page.enable", {}, sessionId);
  await send(
    "Emulation.setDeviceMetricsOverride",
    { width: 1600, height: 900, deviceScaleFactor: 2, mobile: false },
    sessionId,
  );
  await send("Page.navigate", { url: `file:///${svgPath.replace(/\\/g, "/")}` }, sessionId);
  await sleep(1200);
  const { data } = await send(
    "Page.captureScreenshot",
    { format: "png", captureBeyondViewport: false },
    sessionId,
  );
  fs.writeFileSync(pngPath, Buffer.from(data, "base64"));
}

// ─── main ───────────────────────────────────────────────────────────────────
async function main() {
  fs.mkdirSync(OUT, { recursive: true });

  for (const d of DIAGRAMS) {
    const svgPath = path.join(OUT, `${d.slug}.svg`);
    fs.writeFileSync(svgPath, d.svg(), "utf8");
    console.log(`SVG: ${path.relative(ROOT, svgPath)}`);
  }

  const chrome = await launchChrome();
  try {
    for (const d of DIAGRAMS) {
      const svgPath = path.join(OUT, `${d.slug}.svg`);
      const pngPath = path.join(OUT, `${d.slug}.png`);
      await renderPng(chrome.send, svgPath, pngPath);
      console.log(`PNG: ${path.relative(ROOT, pngPath)}`);
    }
  } finally {
    chrome.close();
    chrome.kill();
  }
}

await main();
