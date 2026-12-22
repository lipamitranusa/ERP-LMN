#!/usr/bin/env node
/**
 * Menyusun manifest slide presentasi dari bab-bab manual.
 *
 *   docs/manual/*.md  ->  docs/manual/.build/deck.json
 *
 * Manifest dipakai scripts/export-deck.ps1 untuk membangun file .pptx lewat
 * PowerPoint COM.
 *
 * Jalankan: node scripts/build-deck-manifest.mjs
 */
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");
const DOCS = path.join(ROOT, "docs", "manual");
const BUILD = path.join(DOCS, ".build");

const CHAPTERS = [
  "00-alur-siklus.md",
  "01-pendaftaran.md",
  "02-operasional.md",
  "03-surveior.md",
  "04-rekomendasi.md",
  "05-keuangan.md",
  "06-akuntansi.md",
  "07-master-data.md",
  "08-pengaturan.md",
  "09-glosarium.md",
];

const MAX_BULLET = 118;

/** Membuang markdown dan merapikan teks satu baris. */
function clean(text) {
  return String(text)
    // "**Label ***" = label wajib-diisi; bintang penanda wajib dipertahankan.
    .replace(/\*\*(.+?)\*\*\*\s*/g, "$1 * ")
    .replace(/\*\*(.+?)\*\*/g, "$1")
    .replace(/(^|\s)\*([^*\s][^*]*?)\*(?=\s|$|[.,;:!?])/g, "$1$2")
    .replace(/`(.+?)`/g, "$1")
    .replace(/\[(.+?)\]\((.+?)\)/g, "$1")
    .replace(/\s+/g, " ")
    .trim();
}

/** Memotong teks panjang di batas kata. */
function shorten(text, max = MAX_BULLET) {
  if (text.length <= max) return text;
  const cut = text.slice(0, max);
  const sp = cut.lastIndexOf(" ");
  return (sp > 40 ? cut.slice(0, sp) : cut).trimEnd() + "…";
}

/**
 * Mengumpulkan bullet level atas sebuah sub-bagian.
 * Baris bersambung digabung ke bullet sebelumnya. Bullet bersarang digabung
 * ke induknya bila induknya berakhiran titik dua (induknya cuma judul
 * kelompok); kalau tidak, bullet bersarang tetap diikutkan sebagai butir
 * tersendiri. Pembersihan markdown dilakukan setelah penggabungan supaya
 * penanda tebal yang terpotong antar-baris ikut hilang.
 */
function collectBullets(lines) {
  const out = [];
  let last = null; // butir terakhir pada level mana pun
  for (const raw of lines) {
    const nested = raw.match(/^\s+-\s+(.*)$/);
    if (nested) {
      const parent = out[out.length - 1];
      if (!parent) continue;
      parent.children.push(nested[1]);
      last = { get text() { return parent.children[parent.children.length - 1]; }, set text(v) { parent.children[parent.children.length - 1] = v; } };
      continue;
    }
    const m = raw.match(/^-\s+(.*)$/);
    if (m) {
      const item = { text: m[1], children: [] };
      out.push(item);
      last = item;
      continue;
    }
    // Baris sambungan milik butir terakhir. Markdown mensyaratkan baris
    // sambungan mengindeks, jadi paragraf tanpa indentasi mengakhiri butir.
    if (last && /^\s+\S/.test(raw)) {
      last.text += " " + raw.trim();
    }
  }

  const bullets = [];
  for (const b of out) {
    const text = clean(b.text);
    const children = b.children.map(clean).filter(Boolean);
    if (children.length && /[:：]$/.test(text)) {
      // Induk hanya judul kelompok: gabungkan isinya.
      bullets.push(`${text} ${children.join("; ")}`);
    } else {
      bullets.push(text);
      bullets.push(...children);
    }
  }
  return bullets.filter(Boolean);
}

/**
 * Mengubah isi layar yang berurutan menjadi butir. Paragraf yang ditutup
 * titik dua diperlakukan sebagai judul kelompok: daftar yang menyusulnya
 * digabung ke dalamnya supaya butir tidak berdiri tanpa konteks.
 */
function collectBlocks(blocks) {
  const out = [];
  for (let i = 0; i < blocks.length; i++) {
    const b = blocks[i];
    if (b.kind === "list") {
      out.push(clean(b.text));
      continue;
    }
    const text = clean(b.text);
    if (!text) continue;
    if (b.kind === "para" && /[:：]$/.test(text)) {
      const items = [];
      let j = i + 1;
      while (j < blocks.length && blocks[j].kind === "list") {
        items.push(clean(blocks[j].text));
        j++;
      }
      if (items.length) {
        out.push(`${text} ${items.join("; ")}`);
        i = j - 1;
        continue;
      }
    }
    out.push(text);
  }
  return out.filter(Boolean);
}

/**
 * Mengumpulkan pasangan tanya-jawab: baris tebal penuh sebagai pertanyaan,
 * paragraf berikutnya sebagai jawaban.
 */
function collectQA(lines) {
  const out = [];
  let q = null;
  let answer = [];
  const flush = () => {
    if (q && answer.length) out.push(`${q} — ${answer.join(" ")}`);
    q = null;
    answer = [];
  };
  for (const raw of lines) {
    const bold = raw.match(/^\*\*(.+?)\*\*\s*$/);
    if (bold) {
      flush();
      q = clean(bold[1]);
      continue;
    }
    const text = raw.trim();
    if (!text || text.startsWith("#") || text.startsWith("|") || text.startsWith("---")) continue;
    if (q) answer.push(clean(text));
  }
  flush();
  return out;
}

/** Membaca satu bab menjadi daftar layar. */
function parseChapter(file) {
  const md = fs.readFileSync(path.join(DOCS, file), "utf8");
  const lines = md.split(/\r?\n/);

  const intro = [];
  const screens = [];
  let current = null;
  let subsection = null;
  let inTable = false;
  let lastKind = null;

  const flush = () => {
    if (!current) return;
    if (current.title !== "Layar terkait") {
      screens.push(current);
    }
    current = null;
    subsection = null;
  };

  for (const line of lines) {
    const h2 = line.match(/^##\s+(.+)$/);
    const h3 = line.match(/^###\s+(.+)$/);

    if (h2) {
      flush();
      current = {
        title: clean(h2[1]),
        alamat: "",
        peran: "",
        akses: "",
        image: "",
        bullets: [],
        blocks: [],
        rows: [],
        subsections: {},
      };
      subsection = null;
      inTable = false;
      lastKind = null;
      continue;
    }
    if (h3 && current) {
      subsection = clean(h3[1]);
      current.subsections[subsection] = [];
      lastKind = null;
      continue;
    }
    if (!current) {
      const t = line.trim();
      if (t && !t.startsWith("#") && !t.startsWith(">") && !t.startsWith("---")) intro.push(clean(t));
      continue;
    }
    if (subsection) {
      current.subsections[subsection].push(line);
    }

    const meta = line.match(/^\*\*Alamat:\*\*\s*(.*)$/);
    if (meta) {
      const parts = meta[1].split("·").map((p) => clean(p));
      current.alamat = parts[0] || "";
      current.peran = parts[1] || "";
      current.akses = parts.slice(2).join(" · ") || "";
      continue;
    }
    const img = line.match(/^!\[([^\]]*)\]\((.+)\)$/);
    if (img) {
      current.image = img[2];
      continue;
    }

    // Tabel: simpan baris data sebagai bahan butir.
    if (/^\s*\|/.test(line)) {
      const cells = line
        .trim()
        .replace(/^\|/, "")
        .replace(/\|$/, "")
        .split("|")
        .map((c) => clean(c));
      if (cells.every((c) => /^:?-{2,}:?$/.test(c))) {
        inTable = true;
        continue;
      }
      if (inTable && cells.length >= 2 && !cells.every((c) => c === "")) {
        current.rows.push(cells);
      }
      continue;
    }
    inTable = false;

    // Baris kosong menutup paragraf yang sedang berjalan.
    if (!line.trim()) {
      lastKind = null;
      continue;
    }

    // Isi layar disimpan berurutan: paragraf, daftar, dan kutipan. Dengan
    // urutan ini, paragraf yang ditutup titik dua bisa menggabungkan daftar
    // yang mengikutinya — butir di slide tetap utuh maknanya.
    const li = line.match(/^-\s+(.*)$/);
    const ol = line.match(/^\d+\.\s+(.*)$/);
    if (li || ol) {
      current.blocks.push({ kind: "list", text: (li || ol)[1] });
      lastKind = "list";
    } else if (lastKind === "list" && /^\s+\S/.test(line)) {
      // Baris sambungan butir daftar: diindeks, jadi milik butir di atasnya.
      current.blocks[current.blocks.length - 1].text += " " + line.trim();
    } else if (line.startsWith(">")) {
      const q = line.replace(/^>\s?/, "");
      if (q.trim()) current.blocks.push({ kind: "quote", text: q.trim() });
      lastKind = "quote";
    } else if (!subsection && line.trim() && !line.startsWith("#") && !line.startsWith("---")) {
      // Paragraf: markdown membungkus baris tanpa indentasi, jadi baris
      // kosong menjadi batas paragraf.
      if (lastKind === "para") {
        current.blocks[current.blocks.length - 1].text += " " + line.trim();
      } else {
        current.blocks.push({ kind: "para", text: line.trim() });
        lastKind = "para";
      }
    }
  }
  flush();

  for (const s of screens) {
    const tampil = s.subsections?.["Yang ditampilkan"] || [];
    const aksi = s.subsections?.["Apa yang bisa dilakukan"] || [];

    let bullets = [...collectBullets(tampil), ...collectBullets(aksi)].filter(Boolean);
    if (!bullets.length) {
      // Baris tabel dijadikan butir: "Label — keterangan". Sel yang hanya
      // berisi "—" (placeholder kosong) dilewati.
      bullets = s.rows
        .map((cells) => {
          const label = cells[0];
          const rest = cells.slice(1).filter((c) => c && c !== "—");
          if (!rest.length) return label;
          if (/^\d+$/.test(label)) return `${cells[1]} — ${cells.slice(2).filter((c) => c && c !== "—").join(" · ")}`;
          // Label mirip kode internal (dfo, belum): nama yang tampil lebih
          // dulu, kode menyusul dalam kurung.
          if (/^[a-z0-9_]+$/.test(label)) return `${rest.join(" · ")} (${label})`;
          return `${label} — ${rest.join(" · ")}`;
        })
        .filter(Boolean);
    }
    if (!bullets.length) bullets = collectBlocks(s.blocks);
    if (!bullets.length) {
      // Tanya-jawab: pertanyaan ditebalkan, jawaban paragraf berikutnya.
      const qa = Object.values(s.subsections || {}).flatMap(collectQA);
      bullets = qa.filter(Boolean);
    }

    s.bullets = bullets.slice(0, 3).map((b) => shorten(b));
    delete s.subsections;
    delete s.blocks;
    delete s.rows;
  }

  return { intro: intro.join(" ").slice(0, 220), screens };
}

function main() {
  const chapters = CHAPTERS.map((file) => {
    const md = fs.readFileSync(path.join(DOCS, file), "utf8");
    const title = clean((md.match(/^#\s+(.+)$/m) || [, file])[1]);
    const { intro, screens } = parseChapter(file);
    return {
      no: file.slice(0, 2),
      slug: file.replace(/^\d\d-/, "").replace(/\.md$/, ""),
      title,
      intro,
      screens,
    };
  });

  const deck = {
    title: "Manual ERP Akreditasi Faskes",
    subtitle: "LIPA MITRA NUSA — Lembaga Akreditasi",
    tagline: "Dari pendaftaran Faskes hingga laporan keuangan",
    version: "Versi 1.0 · 6 November 2026",
    diagrams: [
      { slug: "alur-siklus", title: "Tujuh tahap siklus akreditasi" },
      { slug: "alur-pendaftaran", title: "Alur pendaftaran sampai selesai" },
      { slug: "alur-keuangan", title: "Alur keuangan & akuntansi" },
      { slug: "alur-survei", title: "Alur survei, verifikasi & rekomendasi" },
    ],
    chapters,
  };

  fs.mkdirSync(BUILD, { recursive: true });
  const out = path.join(BUILD, "deck.json");
  fs.writeFileSync(out, JSON.stringify(deck, null, 2), "utf8");

  const total = chapters.reduce((n, c) => n + c.screens.length, 0);
  console.log(`Manifest deck: ${path.relative(ROOT, out)}`);
  console.log(`Bab: ${chapters.length}, layar: ${total}`);
}

main();
