#!/usr/bin/env node
/**
 * Menyusun dokumen DOCX untuk presentasi dan flowchart ERP Akreditasi Faskes.
 *
 *   docs/manual/.build/deck.json  ->  docs/manual/.build/deck-docx.html
 *                                 ->  docs/manual/.build/flowchart-docx.html
 *
 * Dua dokumen dibangun dari sumber yang sama:
 *   - deck-docx.html      : versi presentasi, satu slide per halaman (16:9)
 *   - flowchart-docx.html : dokumen alur, satu diagram per bagian
 *
 * Berkas HTML akhir berisi penanda [[IMG-nnn]] supaya gambar bisa disisipkan
 * sebagai gambar tertanam (bukan tautan file) oleh scripts/export-deck-docx.ps1.
 *
 * Jalankan: node scripts/build-deck-docx.mjs
 */
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { DIAGRAM_META } from "./diagram-meta.mjs";

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");
const DOCS = path.join(ROOT, "docs", "manual");
const BUILD = path.join(DOCS, ".build");

// ─── pemuat manifest deck ───────────────────────────────────────────────────
function loadDeck() {
  const manifest = path.join(BUILD, "deck.json");
  if (!fs.existsSync(manifest)) {
    throw new Error(
      `Manifest deck belum ada: ${manifest}\nJalankan dulu: node scripts/build-deck-manifest.mjs`,
    );
  }
  return JSON.parse(fs.readFileSync(manifest, "utf8"));
}

// ─── util ────────────────────────────────────────────────────────────────────
const esc = (s) =>
  String(s ?? "")
    .replace(/&/g, "&amp;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;");

/** Mengganti semua <img> dengan penanda dan mencatat manifest-nya. */
function extractImages(html, manifest, baseDir) {
  let n = Object.keys(manifest).length;
  const out = html.replace(/<img[^>]*src="([^"]+)"[^>]*>/g, (m, src) => {
    const id = String(++n).padStart(3, "0");
    manifest[id] = path.join(baseDir, src.replace(/\//g, path.sep));
    return `[[IMG-${id}]]`;
  });
  return out;
}

// ─── gaya ────────────────────────────────────────────────────────────────────
// Word mengabaikan sebagian CSS, jadi yang penting (ukuran halaman, warna
// tabel, ukuran gambar) ditulis sebagai atribut inline.
//
// Pemenggalan halaman: Word hanya menghormati `page-break-before` pada
// elemen yang berisi konten; `page-break-after` pada <div> diabaikan. Karena
// itu tiap slide memakai kelas .slide-break yang menandai awal halaman baru.
const CSS = `
@page { size: 33.867cm 19.05cm; margin: 0; }
html { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
body {
  font-family: "Segoe UI", "Inter", system-ui, sans-serif;
  color: #0F172A; margin: 0; padding: 0;
  font-size: 10.5pt; line-height: 1.4;
}
.slide-break { page-break-before: always; break-before: page; }
h1, h2, h3 { margin: 0; color: #0F172A; }
p { margin: 0; }
table { border-collapse: collapse; }
img { display: block; }
`;

const BRAND = "#4CAF50";
const BRAND900 = "#1B5E20";
const BRAND50 = "#E8F5E9";
const SLATE900 = "#0F172A";
const SLATE600 = "#475569";
const SLATE500 = "#64748B";
const SLATE200 = "#E2E8F0";
const SLATE100 = "#F1F5F9";
const SLATE50 = "#F8FAFC";
const WHITE = "#FFFFFF";

// ─── komponen slide ──────────────────────────────────────────────────────────
/**
 * Penanda awal halaman baru.
 *
 * Word hanya menghormati `page-break-before` pada paragraf; `page-break-after`
 * pada <div> diabaikan. Paragraf ini jadi pemisah antar slide.
 */
function slideBreak(first) {
  if (first) return "";
  return `<p style="page-break-before:always;font-size:1pt;line-height:1pt;margin:0;">&nbsp;</p>`;
}

/** Pita brand 6px di sisi atas slide. */
function topBar() {
  return `<table width="100%" cellspacing="0" cellpadding="0" style="height:0.18cm;background:${BRAND};"><tr><td></td></tr></table>`;
}

/** Judul bab kecil + judul layar besar + garis aksen. */
function slideHeader(kicker, title) {
  return `
  <table width="100%" cellspacing="0" cellpadding="0" style="margin:0;">
    <tr>
      <td style="padding:0.9cm 1.2cm 0 1.2cm;">
        <p style="font-size:9pt;color:${BRAND900};font-weight:bold;letter-spacing:.04em;">${esc(kicker)}</p>
        <p style="font-size:21pt;font-weight:bold;color:${SLATE900};margin-top:0.12cm;">${esc(title)}</p>
      </td>
    </tr>
    <tr><td style="padding:0.3cm 1.2cm 0 1.2cm;"><table width="100%" cellspacing="0" cellpadding="0" style="height:0.06cm;background:${SLATE200};"><tr><td></td></tr></table></td></tr>
  </table>`;
}

/** Kotak metadata: alamat, peran, syarat akses. */
function metaBox(lines) {
  if (!lines.length) return "";
  const items = lines.map((l) => `<p style="font-size:9pt;color:${SLATE600};margin:0 0 0.12cm 0;">${l}</p>`).join("");
  return `<table width="100%" cellspacing="0" cellpadding="0" style="margin:0.55cm 1.2cm 0 1.2cm;background:${SLATE50};border:1px solid ${SLATE200};">
    <tr><td style="padding:0.45cm 0.55cm;">${items}</td></tr>
  </table>`;
}

/** Daftar butir di panel kanan. */
function bulletList(bullets) {
  if (!bullets.length) return "";
  const items = bullets
    .map(
      (b) =>
        `<tr><td style="padding:0.16cm 0 0.16cm 0;vertical-align:top;width:0.45cm;color:${BRAND};font-size:11pt;">•</td>
             <td style="padding:0.16cm 0;vertical-align:top;font-size:10.5pt;color:#334155;">${esc(b)}</td></tr>`,
    )
    .join("");
  return `<table width="100%" cellspacing="0" cellpadding="0" style="margin:0.55cm 1.2cm 0 1.2cm;">${items}</table>`;
}

/** Screenshot layar, dikunci lebarnya agar tidak meluber. */
function screenshot(src, widthCm, heightCm) {
  if (!src) return "";
  return `<img src="${esc(src)}" width="${Math.round(widthCm * 37.8)}" height="${Math.round(heightCm * 37.8)}" style="width:${widthCm}cm;height:${heightCm}cm;">`;
}

/** Satu slide layar: header + metadata + tangkapan layar + butir. */
function screenSlide(chapter, screen, first) {
  const hasImage = Boolean(screen.image);
  const imgW = hasImage ? 17.4 : 0;
  const panelW = hasImage ? 10.6 : 28.8;

  const meta = [];
  if (screen.alamat) meta.push(`<b>Alamat:</b> ${esc(screen.alamat)}`);
  if (screen.peran) meta.push(`<b>Peran:</b> ${esc(screen.peran)}`);
  if (screen.akses) meta.push(`<b>Syarat akses:</b> ${esc(screen.akses)}`);

  let body;
  if (hasImage) {
    body = `<table width="100%" cellspacing="0" cellpadding="0" style="margin:0.55cm 1.2cm 0 1.2cm;">
      <tr>
        <td style="width:${imgW}cm;vertical-align:top;">
          <table width="100%" cellspacing="0" cellpadding="0" style="background:${SLATE100};"><tr>
            <td style="padding:0.15cm;">${screenshot(screen.image, imgW - 0.3, (imgW - 0.3) * 0.625)}</td>
          </tr></table>
        </td>
        <td style="width:${panelW}cm;vertical-align:top;padding-left:0.5cm;">
          ${metaBox(meta).replace(/margin:0\.55cm 1\.2cm 0 1\.2cm;/, "margin:0;")}
          ${bulletList(screen.bullets).replace(/margin:0\.55cm 1\.2cm 0 1\.2cm;/, "margin:0.45cm 0 0 0;")}
        </td>
      </tr>
    </table>`;
  } else {
    body = `${metaBox(meta)}${bulletList(screen.bullets)}`;
  }

  return `${slideBreak(first)}${topBar()}${slideHeader(chapter.title, screen.title)}${body}`;
}

/** Slide pembuka bab: nomor besar, judul, ringkasan, daftar layar. */
function chapterSlide(chapter, first) {
  const list = (chapter.screens || []).map((s) => `<p style="font-size:9.5pt;color:${SLATE100};margin:0 0 0.1cm 0;">• ${esc(s.title)}</p>`).join("");
  const intro = chapter.intro
    ? `<p style="font-size:11pt;color:${SLATE200};margin-top:0.7cm;">${esc(chapter.intro)}</p>`
    : "";
  return `${slideBreak(first)}
    <table width="100%" cellspacing="0" cellpadding="0" style="height:18.5cm;background:${BRAND900};">
      <tr><td style="padding:0 0 0 0;">
        <table width="100%" cellspacing="0" cellpadding="0" style="height:0.2cm;background:${BRAND};"><tr><td></td></tr></table>
        <div style="padding:4.2cm 4cm 0 4cm;">
          <p style="font-size:12pt;color:${BRAND};font-weight:bold;letter-spacing:.08em;">BAB ${esc(chapter.no)}</p>
          <p style="font-size:30pt;color:${WHITE};font-weight:bold;margin-top:0.35cm;">${esc(chapter.title.replace(/^Bab\s+\d+\s+—\s+/, ""))}</p>
          <table width="100%" cellspacing="0" cellpadding="0" style="margin-top:0.5cm;width:5cm;"><tr><td style="height:0.1cm;background:${BRAND};"></td></tr></table>
          ${intro}
          <div style="margin-top:1.1cm;max-width:20cm;">${list}</div>
        </div>
      </td></tr>
    </table>`;
}

/** Slide sampul. */
function coverSlide(deck, first) {
  const totalScreens = (deck.chapters || []).reduce((n, c) => n + (c.screens || []).length, 0);
  return `${slideBreak(first)}
    <table width="100%" cellspacing="0" cellpadding="0" style="height:18.5cm;background:${WHITE};">
      <tr><td style="padding:0;">
        <table width="100%" cellspacing="0" cellpadding="0" style="height:0.3cm;background:${BRAND};"><tr><td></td></tr></table>
        <table width="100%" cellspacing="0" cellpadding="0" style="height:5.6cm;"><tr><td style="padding:0 3.2cm;">
          <table width="100%" cellspacing="0" cellpadding="0" style="width:0.35cm;"><tr><td style="height:4.4cm;background:${BRAND};"></td></tr></table>
        </td></tr></table>
        <table width="100%" cellspacing="0" cellpadding="0"><tr><td style="padding:0 3.2cm 0 4.4cm;">
          <p style="font-size:30pt;font-weight:bold;color:${SLATE900};">${esc(deck.title)}</p>
          <p style="font-size:15pt;color:${SLATE600};margin-top:0.35cm;">${esc(deck.subtitle)}</p>
          <p style="font-size:12pt;color:${SLATE500};margin-top:0.25cm;">${esc(deck.tagline)}</p>
          <p style="font-size:10pt;color:${BRAND900};font-weight:bold;margin-top:0.8cm;">Panduan Penggunaan</p>
        </td></tr></table>
        <table width="100%" cellspacing="0" cellpadding="0" style="height:1.7cm;background:${BRAND50};">
          <tr>
            <td style="padding:0 3.2cm;font-size:10.5pt;color:${SLATE600};">${esc(deck.version)}</td>
            <td style="padding:0 3.2cm;font-size:10.5pt;color:${SLATE600};text-align:right;">${deck.chapters.length} bab · ${totalScreens} layar · ${DIAGRAM_META.length} diagram alur</td>
          </tr>
        </table>
      </td></tr>
    </table>`;
}

/** Slide daftar isi. */
function agendaSlide(deck) {
  const half = Math.ceil(deck.chapters.length / 2);
  const col = (list) =>
    list
      .map(
        (ch) => `<table width="100%" cellspacing="0" cellpadding="0" style="margin-bottom:0.5cm;">
          <tr><td style="background:${WHITE};border-left:0.12cm solid ${BRAND};padding:0.4cm 0.5cm;">
            <p style="font-size:10.5pt;font-weight:bold;color:${SLATE900};">${esc(ch.title)}</p>
            <p style="font-size:8.5pt;color:${SLATE500};margin-top:0.1cm;">${(ch.screens || []).length} layar</p>
          </td></tr>
        </table>`,
      )
      .join("");
  return `${slideBreak(false)}
    ${topBar()}
    <div style="padding:1.3cm 1.2cm 0 1.2cm;">
      <p style="font-size:22pt;font-weight:bold;color:${SLATE900};">Isi presentasi</p>
      <table width="100%" cellspacing="0" cellpadding="0" style="margin-top:0.4cm;width:3.5cm;"><tr><td style="height:0.1cm;background:${BRAND};"></td></tr></table>
    </div>
    <table width="100%" cellspacing="0" cellpadding="0" style="margin:1.1cm 1.2cm 0 1.2cm;">
      <tr>
        <td style="width:50%;vertical-align:top;padding-right:0.4cm;">${col(deck.chapters.slice(0, half))}</td>
        <td style="width:50%;vertical-align:top;padding-left:0.4cm;">${col(deck.chapters.slice(half))}</td>
      </tr>
    </table>`;
}

/** Slide penutup. */
function closingSlide(deck) {
  return `${slideBreak(false)}
    <table width="100%" cellspacing="0" cellpadding="0" style="height:18.5cm;background:${BRAND900};">
      <tr><td style="padding:0;">
        <table width="100%" cellspacing="0" cellpadding="0" style="height:0.2cm;background:${BRAND};"><tr><td></td></tr></table>
        <div style="padding:7cm 4cm 0 4cm;">
          <p style="font-size:28pt;font-weight:bold;color:${WHITE};">Terima kasih</p>
          <table width="100%" cellspacing="0" cellpadding="0" style="margin-top:0.5cm;width:5cm;"><tr><td style="height:0.1cm;background:${BRAND};"></td></tr></table>
          <p style="font-size:11.5pt;color:${SLATE200};margin-top:0.9cm;max-width:20cm;">Manual lengkap, tangkapan layar, dan diagram alur tersedia di folder docs/manual.</p>
          <p style="font-size:10.5pt;color:${SLATE100};margin-top:0.6cm;">Manual ERP Akreditasi Faskes · ${esc(deck.version)}</p>
        </div>
      </td></tr>
    </table>`;
}

// ─── dokumen presentasi ──────────────────────────────────────────────────────
function buildDeckHtml(deck) {
  const slides = [];
  slides.push(coverSlide(deck, true));
  slides.push(agendaSlide(deck));

  let first = false;
  for (const chapter of deck.chapters) {
    slides.push(chapterSlide(chapter, first));
    first = false;
    for (const screen of chapter.screens || []) {
      slides.push(screenSlide(chapter, screen, first));
      first = false;
    }
  }
  slides.push(closingSlide(deck));

  return `<!doctype html>
<html lang="id">
<head><meta charset="utf-8"><title>${esc(deck.title)}</title><style>${CSS}</style></head>
<body>${slides.join("\n")}</body>
</html>`;
}

// ─── dokumen flowchart ───────────────────────────────────────────────────────
// Satu diagram per bagian: gambar diagram + tabel langkah, plus catatan kaki
// yang memuat прави gatekeeper.
const FLOW_CSS = `
@page { size: A4 portrait; margin: 16mm 15mm 15mm; }
html { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
body {
  font-family: "Segoe UI", "Inter", system-ui, sans-serif;
  color: #0F172A; margin: 0; font-size: 10.5pt; line-height: 1.45;
}
h1, h2, h3 { margin: 0; color: #0F172A; }
p { margin: 0; }
table { border-collapse: collapse; }
img { display: block; }
.section-break { page-break-before: always; break-before: page; }
`;

function flowSection(meta, index) {
  // Tabel langkah per kelompok; nomor urut dimulai ulang tiap kelompok.
  const tables = meta.groups
    .map((g) => {
      const rows = g.items
        .map(
          (it) => `<tr>
        <td style="width:1.1cm;padding:0.3cm 0;border-bottom:1px solid ${SLATE200};vertical-align:top;font-size:10pt;color:${BRAND};font-weight:bold;">${esc(it.no)}</td>
        <td style="padding:0.3cm 0;border-bottom:1px solid ${SLATE200};vertical-align:top;">
          <p style="font-size:10.5pt;font-weight:bold;color:${SLATE900};">${esc(it.title)}</p>
          ${it.detail ? `<p style="font-size:9.5pt;color:${SLATE600};margin-top:0.08cm;">${esc(it.detail)}</p>` : ""}
          ${it.actor ? `<p style="font-size:9pt;color:${BRAND900};margin-top:0.08cm;">Pelaku: ${esc(it.actor)}</p>` : ""}
        </td>
      </tr>`,
        )
        .join("");
      return `<h3 style="font-size:11.5pt;font-weight:bold;color:${BRAND900};margin:0.9cm 0 0.25cm 0;">${esc(g.title)}</h3>
      <table width="100%" cellspacing="0" cellpadding="0">${rows}</table>`;
    })
    .join("");

  const png = path.join("diagrams", `${meta.slug}.png`);

  return `<p class="section-break" style="page-break-before:always;font-size:1pt;line-height:1pt;margin:0;">&nbsp;</p>
    <p style="font-size:9pt;color:${BRAND900};font-weight:bold;letter-spacing:.06em;">DIAGRAM ALUR ${index}</p>
    <p style="font-size:19pt;font-weight:bold;color:${SLATE900};margin-top:0.15cm;">${esc(meta.heading)}</p>
    <p style="font-size:10.5pt;color:${SLATE500};margin-top:0.2cm;">${esc(meta.subtitle)}</p>
    <table width="100%" cellspacing="0" cellpadding="0" style="margin-top:0.4cm;width:4cm;"><tr><td style="height:0.08cm;background:${BRAND};"></td></tr></table>
    <img src="${esc(png)}" width="650" height="366" style="width:18cm;height:10.1cm;margin-top:0.6cm;border:1px solid ${SLATE200};">
    ${tables}`;
}

function buildFlowchartHtml(deck) {
  const toc = DIAGRAM_META.map(
    (m, i) =>
      `<tr><td style="padding:0.35cm 0;border-bottom:1px solid ${SLATE200};width:1.2cm;font-size:10pt;color:${BRAND};font-weight:bold;">${i + 1}</td>
          <td style="padding:0.35cm 0;border-bottom:1px solid ${SLATE200};font-size:10.5pt;color:${SLATE900};">${esc(m.heading)}</td></tr>`,
  ).join("");

  const cover = `<div>
    <p style="font-size:9pt;color:${BRAND900};font-weight:bold;letter-spacing:.06em;">LIPA MITRA NUSA</p>
    <p style="font-size:26pt;font-weight:bold;color:${SLATE900};margin-top:0.3cm;">Flowchart Alur ERP Akreditasi Faskes</p>
    <p style="font-size:13pt;color:${SLATE600};margin-top:0.3cm;">Diagram alur siklus, pendaftaran, keuangan, dan survei</p>
    <table width="100%" cellspacing="0" cellpadding="0" style="margin-top:0.7cm;width:4cm;"><tr><td style="height:0.1cm;background:${BRAND};"></td></tr></table>
    <p style="font-size:10.5pt;color:${SLATE500};margin-top:0.7cm;">${esc(deck.version)}</p>
    <h3 style="font-size:12pt;font-weight:bold;color:${SLATE900};margin:1.6cm 0 0.3cm 0;">Daftar diagram</h3>
    <table width="100%" cellspacing="0" cellpadding="0">${toc}</table>
  </div>`;

  const sections = DIAGRAM_META.map((m, i) => flowSection(m, i + 1)).join("\n");

  return `<!doctype html>
<html lang="id">
<head><meta charset="utf-8"><title>Flowchart Alur ERP Akreditasi Faskes</title><style>${FLOW_CSS}</style></head>
<body>${cover}${sections}</body>
</html>`;
}

// ─── main ────────────────────────────────────────────────────────────────────
function main() {
  fs.mkdirSync(BUILD, { recursive: true });
  const deck = loadDeck();

  // Manifest gambar: id -> path absolut. Kedua dokumen berbagi satu manifest
  // karena gambar yang dipakai sama (diagram PNG dan tangkapan layar).
  const manifest = {};

  const deckHtml = extractImages(
    buildDeckHtml(deck),
    manifest,
    DOCS,
  );
  fs.writeFileSync(path.join(BUILD, "deck-docx.html"), deckHtml, "utf8");

  const flowHtml = extractImages(
    buildFlowchartHtml(deck),
    manifest,
    DOCS,
  );
  fs.writeFileSync(path.join(BUILD, "flowchart-docx.html"), flowHtml, "utf8");

  fs.writeFileSync(
    path.join(BUILD, "deck-docx-manifest.json"),
    JSON.stringify(manifest, null, 2),
    "utf8",
  );

  const slides = 2 + deck.chapters.length + deck.chapters.reduce((n, c) => n + (c.screens || []).length, 0) + 1;
  console.log(`Deck HTML   : ${path.relative(ROOT, path.join(BUILD, "deck-docx.html"))} (${slides} slide)`);
  console.log(`Flow HTML   : ${path.relative(ROOT, path.join(BUILD, "flowchart-docx.html"))} (${DIAGRAM_META.length} diagram)`);
  console.log(`Gambar      : ${Object.keys(manifest).length}`);
}

main();
